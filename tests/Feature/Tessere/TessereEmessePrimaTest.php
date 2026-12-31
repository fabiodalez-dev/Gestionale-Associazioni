<?php

namespace Tests\Feature\Tessere;

use App\Models\Account;
use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Models\Movimento;
use App\Models\PromemoriaInviato;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Riunione;
use App\Models\SedutaAmmissione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\CalcoloQuota;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\RinnovoService;
use App\Services\Tessere\TesseraIssuer;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Issue #220 — tessere e quote registrate prima dell'inizio dell'anno
 * sociale: ad anno solare la tessera 2026 di febbraio, poi il 20 ottobre si
 * passa al 15 ottobre. Senza una scelta il socio non può rinnovare; con la
 * scelta la tessera vale per l'anno nuovo o, con la quota, per quello prima.
 */
class TessereEmessePrimaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-02-10 09:00:00');

        $this->associazione = Associazione::factory()->create(['nome' => 'Circolo Prova', 'costo_tessera' => 30, 'frontend_pubblico_attivo' => true]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    private function socio(string $cognome = 'Rossi', ?Associazione $associazione = null): Socio
    {
        return Socio::factory()->create(['associazione_id' => ($associazione ?? $this->associazione)->id, 'nome' => 'Anna', 'cognome' => $cognome, 'stato' => Socio::STATO_ATTIVO, 'data_iscrizione' => '2026-02-10']);
    }

    /** @param array<string, mixed> $dati */
    private function quota(Socio $socio, array $dati = []): Quota
    {
        return Quota::factory()->create($dati + [
            'associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id, 'anno' => 2026, 'importo' => 30, 'tipo' => 'Quota Associativa',
            'data_scadenza' => '2026-12-31', 'data_pagamento' => null,
        ]);
    }

    private function tessera(Socio $socio): Tessera
    {
        return app(TesseraIssuer::class)->emetti($socio, ['anno_validita' => 2026]);
    }

    /** Tessera e quota pagata di un anno solare passato, fatte a febbraio di quell'anno. */
    private function annoPassato(Socio $socio, int $anno): void
    {
        Tessera::factory()->create(['associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id, 'numero_tessera' => $anno.sprintf('%04d', Tessera::withoutGlobalScopes()->count() + 1), 'anno_validita' => $anno, 'data_emissione' => "{$anno}-02-01", 'data_scadenza' => "{$anno}-12-31", 'stato' => Tessera::STATO_SCADUTA]);
        $this->quota($socio, ['anno' => $anno, 'data_scadenza' => "{$anno}-12-31", 'data_pagamento' => "{$anno}-02-01", 'created_at' => "{$anno}-02-01 09:00:00"]);
    }

    private function sollecito(Socio $socio, int $anno): PromemoriaInviato
    {
        return PromemoriaInviato::query()->create(['associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id, 'tipo' => SollecitoQuoteService::TIPO_SOLLECITO_QUOTA, 'step' => $anno, 'inviato_at' => now()]);
    }

    /** @return array{list<int>, list<int>} anni delle tessere valide e delle quote del socio */
    private function anni(Socio $socio): array
    {
        return [
            Tessera::withoutGlobalScopes()->where('socio_id', $socio->id)->where('stato', '<>', Tessera::STATO_ANNULLATA)->orderBy('data_emissione')->pluck('anno_validita')->all(),
            Quota::withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('data_scadenza')->pluck('anno')->all(),
        ];
    }

    private function cambiaAnno(?Associazione $associazione = null): void
    {
        $this->travelTo('2026-10-20 09:00:00');
        ($associazione ?? $this->associazione)->fresh()->tesseramento()->aggiorna(['tipo_scadenza_default' => 'sociale', 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10]);
    }

    private function scegli(string $scelta, int $anno = 2026, ?Utente $utente = null): TestResponse
    {
        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.anno-sociale.emesse-prima'), ['scelta' => $scelta, 'anno' => $anno]);
    }

    private function pagina(): TestResponse
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('configurazioni.index', ['section' => 'tesseramento']))->assertOk();
    }

    /** @return array<string, array<string, mixed>> tutto ciò che non deve cambiare o che si confronta fra due esecuzioni */
    private function fotografia(): array
    {
        return [
            'tessere' => Tessera::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all(),
            'quote' => Quota::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }

    public function test_una_quota_annullata_segue_le_altre_e_non_si_conta(): void
    {
        $socio = $this->socio();
        $this->tessera($socio);
        $this->quota($socio, ['data_pagamento' => '2026-02-10']);
        $annullata = $this->quota($socio);
        $annullata->forceFill(['annullata_at' => now()])->save();
        $this->cambiaAnno();
        $this->scegli('anno_prima')->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'quote 1.'));
        $this->assertSame([[2025], [2025, 2025]], $this->anni($socio));
    }

    public function test_senza_una_scelta_il_socio_non_puo_rinnovare_e_la_pagina_lo_dice(): void
    {
        $socio = $this->socio();
        $this->quota($socio, ['data_pagamento' => '2026-02-10']);
        $this->tessera($socio);
        $this->travelTo('2026-10-20 09:00:00');

        $this->followRedirects($this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])->post(route('configurazioni.tesseramento'), [
            'tipo_scadenza_default' => 'sociale', 'giorni_notifica_scadenza' => 30, 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10,
        ]))->assertOk()->assertSee('Non è ancora salvato')->assertSee('questi soci non si possono rinnovare')->assertDontSee('data-emesse-prima', false);

        $this->cambiaAnno();
        $rinnovi = app(RinnovoService::class);
        $this->assertSame([2026, false], [$rinnovi->annoRinnovo($socio), $rinnovi->puoRinnovare($socio)]);
        $this->assertSame(0, app(AperturaAnnoService::class)->apri($this->associazione->fresh(), 2026));

        $this->pagina()->assertSee('data-emesse-prima="2026"', false)->assertSee('Da decidere: una tessera e una quota di prima del 15/10/2026')
            ->assertSee('Valevano per il 2025/2026')->assertSee('Valgono anche per il 2026/2027')->assertSee('questi soci non si possono rinnovare');
    }

    public function test_valevano_per_l_anno_prima_e_il_socio_puo_rinnovare(): void
    {
        $socio = $this->socio();
        $quota = $this->quota($socio);
        app(PaymentService::class)->registerOfflinePayment($quota, 'contanti', '2026-02-10', $this->admin);
        $tessera = Tessera::withoutGlobalScopes()->where('socio_id', $socio->id)->first() ?? $this->tessera($socio);
        $annullata = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno_validita' => 2026, 'stato' => Tessera::STATO_ANNULLATA, 'data_emissione' => '2026-02-09', 'data_scadenza' => '2026-12-31']);
        $ferme = fn (): array => [
            Ricevuta::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all(),
            Movimento::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all(),
            Quota::withoutGlobalScopes()->findOrFail($quota->id)->only(['importo', 'data_scadenza', 'data_pagamento', 'metodo_pagamento', 'stato', 'codice_pagamento']),
            Tessera::withoutGlobalScopes()->findOrFail($tessera->id)->only(['numero_tessera', 'data_emissione', 'data_scadenza', 'tipo_scadenza', 'stato']),
        ];
        $prima = $ferme();
        $this->assertNotEmpty($prima[1]);

        $this->cambiaAnno();
        $this->scegli('anno_prima')->assertSessionHas('success', "Passati all'anno sociale 2025/2026: tessere 2, quote 1. Questi soci ora possono rinnovare.");

        $this->assertSame([2025, 2025, 2025], [$tessera->fresh()->anno_validita, $annullata->fresh()->anno_validita, $quota->fresh()->anno]);
        $this->assertEquals($prima, $ferme());
        $this->assertSame(1, Activity::query()->where('event', 'tessere_emesse_prima')->where('causer_id', $this->admin->id)->count());
        $this->pagina()->assertDontSee('data-emesse-prima', false);

        $rinnovi = app(RinnovoService::class);
        $this->assertSame([2026, true], [$rinnovi->annoRinnovo($socio), $rinnovi->puoRinnovare($socio)]);
        $nuova = $rinnovi->quotaPerRinnovo($socio);
        $this->assertSame([2026, null], [$nuova?->anno, $nuova?->data_pagamento]);
        app(PaymentService::class)->registerOfflinePayment($nuova, 'contanti', '2026-10-20', $this->admin);
        $emessa = Tessera::withoutGlobalScopes()->where('socio_id', $socio->id)->where('anno_validita', 2026)->sole();
        $this->assertSame(['2027-10-14', 'sociale'], [$emessa->data_scadenza->toDateString(), $emessa->tipo_scadenza]);
        $this->assertNotSame($tessera->numero_tessera, $emessa->numero_tessera);

        // Ripetuta: la tessera nuova non è un caso, e non cambia più niente
        $foto = $this->fotografia();
        $this->scegli('anno_prima')->assertSessionHas('success', 'Nessuna tessera da spostare.');
        $this->assertSame($foto, $this->fotografia());
    }

    public function test_anche_l_anno_scelto_nella_seduta_di_ammissione_passa_a_quello_prima(): void
    {
        $seduta = fn (int $anno, string $registrata, ?Associazione $di = null): SedutaAmmissione => SedutaAmmissione::query()->create([
            'associazione_id' => ($di ?? $this->associazione)->id,
            'riunione_id' => Riunione::factory()->create(['associazione_id' => ($di ?? $this->associazione)->id])->id,
            'anno_tesseramento' => $anno, 'registrata_at' => $registrata,
        ]);
        $socio = $this->socio();
        $this->quota($socio);
        $this->tessera($socio);
        // Febbraio; la mezzanotte del 15 ottobre in Italia sono le 22 UTC del 14
        $spostate = [$seduta(2026, '2026-02-10 09:00:00'), $seduta(2026, '2026-10-14 21:59:00')];
        $ferme = [$seduta(2026, '2026-10-14 22:00:00'), $seduta(2025, '2026-01-05 09:00:00'), $seduta(2026, '2026-02-10 09:00:00', Associazione::factory()->create())];
        $anni = fn (array $sedute): array => array_map(fn (SedutaAmmissione $s): ?int => SedutaAmmissione::query()->withoutGlobalScopes()->findOrFail($s->id)->anno_tesseramento, $sedute);

        $this->cambiaAnno();
        $this->scegli('anno_prima')->assertSessionHas('success');
        $this->assertSame([[2025, 2025], [2026, 2025, 2026]], [$anni($spostate), $anni($ferme)]);

        // Ripetuta non le sposta ancora
        $this->scegli('anno_prima');
        $this->assertSame([[2025, 2025], [2026, 2025, 2026]], [$anni($spostate), $anni($ferme)]);
    }

    public function test_se_le_tessere_valgono_per_l_anno_nuovo_la_seduta_resta_com_e(): void
    {
        $socio = $this->socio();
        $this->tessera($socio);
        $seduta = SedutaAmmissione::query()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => Riunione::factory()->create(['associazione_id' => $this->associazione->id])->id, 'anno_tesseramento' => 2026, 'registrata_at' => now()]);

        $this->cambiaAnno();
        $this->scegli('valgono_ancora')->assertSessionHasNoErrors();

        $this->assertSame(2026, SedutaAmmissione::query()->withoutGlobalScopes()->findOrFail($seduta->id)->anno_tesseramento);
    }

    public function test_valgono_anche_per_l_anno_nuovo(): void
    {
        $socio = $this->socio();
        $quota = $this->quota($socio, ['data_pagamento' => '2026-02-10']);
        $tessera = $this->tessera($socio);
        $annuale = $this->tessera($this->socio('Verdi'));
        $annuale->update(['tipo_scadenza' => 'annuale', 'data_scadenza' => '2027-02-10']);
        $this->cambiaAnno();

        $this->scegli('valgono_ancora')->assertSessionHas('success', "Tessere portate alla fine dell'anno sociale 2026/2027: 2.");
        $this->assertSame([2026, '2027-10-14', 'sociale', 2026], [$tessera->fresh()->anno_validita, $tessera->fresh()->data_scadenza->toDateString(), $tessera->fresh()->tipo_scadenza, $quota->fresh()->anno]);
        $this->assertSame('2027-10-14', $annuale->fresh()->data_scadenza->toDateString());

        $foto = $this->fotografia();
        $this->scegli('valgono_ancora')->assertSessionHas('success', 'Nessuna tessera da prolungare.');
        $this->scegli('anno_prima')->assertSessionHas('success', 'Nessuna tessera da spostare.');
        $this->assertSame($foto, $this->fotografia());
        $this->pagina()->assertDontSee('data-emesse-prima', false);
    }

    public function test_chi_ha_qualcosa_nato_ad_anno_iniziato_o_un_pagamento_aperto_resta_com_e_con_il_motivo(): void
    {
        $conTessera = $this->socio('Conti');
        $this->tessera($conTessera);
        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $conTessera->id, 'anno_validita' => 2025, 'data_emissione' => '2025-11-20', 'data_scadenza' => '2025-12-31', 'stato' => Tessera::STATO_SCADUTA]);
        $conQuota = $this->socio('Bruni');
        $this->tessera($conQuota);
        $this->quota($conQuota, ['anno' => 2025, 'created_at' => '2025-11-20 09:00:00']);
        $sepa = $this->socio('Sala');
        $this->tessera($sepa);
        $addebitata = $this->quota($sepa);
        $mandato = MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $sepa->id, 'riferimento' => 'M1', 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Prova', 'firmato_il' => '2026-01-01']);
        $distinta = DistintaSepa::query()->create(['associazione_id' => $this->associazione->id, 'messaggio' => 'D1', 'addebito_il' => '2026-10-25', 'totale' => 30]);
        AddebitoSepa::query()->create(['associazione_id' => $this->associazione->id, 'distinta_id' => $distinta->id, 'mandato_id' => $mandato->id, 'quota_id' => $addebitata->id, 'importo' => 30, 'descrizione' => 'Quota', 'esito' => AddebitoSepa::ESITO_IN_CORSO]);
        $online = $this->socio('Orsi');
        $this->tessera($online);
        $aperta = $this->quota($online);
        $avvisato = $this->socio('Dini');
        $this->tessera($avvisato);
        $this->quota($avvisato)->forceFill(['preavviso_decadenza_il' => '2026-09-01', 'preavviso_decadenza_entro' => '2026-11-01'])->save();
        // Il blocco vale anche se sta in un anno precedente
        $vecchia = $this->socio('Volpi');
        $this->tessera($vecchia);
        $apertaPrima = $this->quota($vecchia, ['anno' => 2025, 'created_at' => '2025-02-01 09:00:00']);
        // Non pagata e senza niente di aperto: si sposta, con il suo sollecito
        $libero = $this->socio('Zanetti');
        $this->tessera($libero);
        $daPagare = $this->quota($libero);
        $sollecito = $this->sollecito($libero, 2026);

        $this->cambiaAnno();
        CalcoloQuota::checkoutAperto($aperta);
        CalcoloQuota::checkoutAperto($apertaPrima);
        $foto = Tessera::withoutGlobalScopes()->where('socio_id', '!=', $libero->id)->orderBy('id')->pluck('anno_validita', 'id')->all();

        $this->pagina()->assertSee('Da decidere: 7 tessere e 4 quote')->assertSee('6 soci non si possono passare al 2025/2026')
            ->assertSeeInOrder([
                'Bruni Anna', 'la quota 2025/2026 è stata registrata ad anno già iniziato',
                'Conti Anna', "la tessera 2025/2026 vale davvero per quell'anno: emessa il 20/11/2025, scade il 31/12/2025",
                'Dini Anna', 'per la quota 2026/2027 è partito il preavviso di decadenza', 'Orsi Anna', 'per la quota 2026/2027 è aperto un pagamento online',
                'Sala Anna', 'la quota 2026/2027 è in un addebito SEPA', 'Volpi Anna', 'per la quota 2025/2026 è aperto un pagamento online',
            ])->assertDontSee('anche gli anni precedenti');
        $this->scegli('anno_prima')->assertSessionHas('success', "Passati all'anno sociale 2025/2026: tessere 1, quote 1. Questi soci ora possono rinnovare.");

        $this->assertSame($foto, Tessera::withoutGlobalScopes()->where('socio_id', '!=', $libero->id)->orderBy('id')->pluck('anno_validita', 'id')->all());
        $this->assertSame([2026, 2026, 2025, 2025], [$addebitata->fresh()->anno, $aperta->fresh()->anno, $apertaPrima->fresh()->anno, $daPagare->fresh()->anno]);
        $this->assertSame(2025, (int) $sollecito->fresh()->step);
        // I rimasti restano in elenco e possono avere l'altra scelta
        $this->pagina()->assertSee('data-emesse-prima="2026"', false)->assertDontSee('Valevano per il 2025/2026');
        $this->scegli('valgono_ancora')->assertSessionHas('success', "Tessere portate alla fine dell'anno sociale 2026/2027: 6.");
    }

    public function test_chi_ha_piu_anni_li_scala_tutti_fino_al_primo_libero_e_puo_rinnovare(): void
    {
        $altra = Associazione::factory()->create(['nome' => 'Altra associazione', 'costo_tessera' => 30]);
        $socio = $this->socio();
        $conBuco = $this->socio('Bianchi');
        $altrui = $this->socio('Neri', $altra);
        foreach ([$socio, $altrui] as $s) {
            $this->annoPassato($s, 2024);
            $this->annoPassato($s, 2025);
        }
        $this->annoPassato($conBuco, 2024);
        foreach ([$socio, $conBuco, $altrui] as $s) {
            $this->tessera($s);
            $this->quota($s, ['data_pagamento' => '2026-02-10']);
        }
        $annullata = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'numero_tessera' => '20259999', 'anno_validita' => 2025, 'stato' => Tessera::STATO_ANNULLATA, 'data_emissione' => '2025-01-20', 'data_scadenza' => '2025-12-31']);
        $solleciti = [$this->sollecito($socio, 2024), $this->sollecito($socio, 2025), $this->sollecito($socio, 2025), $this->sollecito($socio, 2026)];
        $fermo = $this->sollecito($conBuco, 2024);
        $sollecitoAltrui = $this->sollecito($altrui, 2025);
        $this->cambiaAnno();
        $this->cambiaAnno($altra);

        // Tutto tranne l'anno resta uguale
        $senzaAnno = fn (): array => array_map(fn (array $righe): array => array_map(fn (array $r): array => array_diff_key($r, array_flip(['anno', 'anno_validita', 'anno_non_annullata', 'updated_at'])), $righe), $this->fotografia());
        $prima = $senzaAnno();

        $testo = "Per un socio passano all'anno prima anche gli anni precedenti, fino al 2023/2024.";
        $this->pagina()->assertSee('Passare al 2025/2026 tessere e quote di 2 soci? '.$testo)->assertSee($testo.' Lo spostamento non si può annullare')->assertSee($testo.' Ogni tessera');
        $this->scegli('anno_prima')->assertSessionHas('success', "Passati all'anno prima: tessere 5, quote 4. Anche gli anni precedenti per un socio, fino al 2023/2024. Questi soci ora possono rinnovare.");

        $this->assertSame([[2023, 2024, 2025], [2023, 2024, 2025]], $this->anni($socio));
        $this->assertSame([[2024, 2025], [2024, 2025]], $this->anni($conBuco));
        $this->assertSame([[2024, 2025, 2026], [2024, 2025, 2026]], $this->anni($altrui));
        $this->assertSame(2024, $annullata->fresh()->anno_validita);
        $this->assertEquals($prima, $senzaAnno());
        $this->assertSame([2023, 2024, 2024, 2025, 2024, 2025], array_map(fn (PromemoriaInviato $p): int => (int) $p->fresh()->step, [...$solleciti, $fermo, $sollecitoAltrui]));
        $registro = Activity::query()->where('event', 'tessere_emesse_prima')->sole()->properties;
        $this->assertSame([2, 1, 3], [$registro['soci'], $registro['soci_anni_precedenti'], $registro['anni']]);

        // Ripetuta non scala una seconda volta, né prima né dopo il rinnovo
        $foto = $this->fotografia();
        $this->scegli('anno_prima')->assertSessionHas('success', 'Nessuna tessera da spostare.');
        $this->assertSame($foto, $this->fotografia());

        $rinnovi = app(RinnovoService::class);
        $this->assertSame([2026, true], [$rinnovi->annoRinnovo($socio), $rinnovi->puoRinnovare($socio)]);
        app(PaymentService::class)->registerOfflinePayment($rinnovi->quotaPerRinnovo($socio), 'contanti', '2026-10-20', $this->admin);
        $this->assertSame([2023, 2024, 2025, 2026], $this->anni($socio)[0]);
        $foto = $this->fotografia();
        $this->scegli('anno_prima')->assertSessionHas('success', 'Nessuna tessera da spostare.');
        $this->assertSame($foto, $this->fotografia());
    }

    public function test_un_anno_vecchio_iniziato_tiene_fermo_tutto_il_socio(): void
    {
        $socio = $this->socio();
        $this->annoPassato($socio, 2025);
        $this->tessera($socio);
        // Pagata a novembre 2024: quella del 2024/2025 è già al posto giusto
        $this->quota($socio, ['anno' => 2024, 'data_scadenza' => '2024-12-31', 'data_pagamento' => '2024-11-05', 'created_at' => '2024-11-05 09:00:00']);
        $this->cambiaAnno();
        $foto = $this->fotografia();

        $this->pagina()->assertSee('la quota 2024/2025 è stata registrata ad anno già iniziato')->assertDontSee('Valevano per il 2025/2026');
        $this->scegli('anno_prima')->assertSessionHas('success', 'Nessuna tessera da spostare.');
        $this->assertSame($foto, $this->fotografia());
        $this->assertSame(0, Activity::query()->where('event', 'tessere_emesse_prima')->count());
    }

    public function test_una_quota_fatta_dopo_l_inizio_resta_dell_anno_nuovo(): void
    {
        $socio = $this->socio();
        $this->tessera($socio);
        $this->cambiaAnno();
        $quota = $this->quota($socio);

        $this->scegli('anno_prima')->assertSessionHas('success', "Passati all'anno sociale 2025/2026: tessere 1, quote 0. Questi soci ora possono rinnovare.");
        $this->assertSame(2026, $quota->fresh()->anno);
        $this->assertTrue($quota->is(app(RinnovoService::class)->quotaPerRinnovo($socio)));
    }

    public function test_permessi_altra_associazione_e_chi_non_ha_cambiato_anno(): void
    {
        $altra = Associazione::factory()->create(['nome' => 'Altra associazione']);
        $altrui = $this->tessera($this->socio('Neri', $altra));
        $propria = $this->tessera($this->socio());

        // Anno solare: non c'è niente da scegliere
        $this->travelTo('2026-10-20 09:00:00');
        $this->scegli('anno_prima')->assertNotFound();
        $this->pagina()->assertDontSee('data-emesse-prima', false);

        $this->cambiaAnno();
        $this->cambiaAnno($altra);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole('operatore');
        $this->scegli('anno_prima', utente: $operatore)->assertForbidden();
        $this->scegli('altro')->assertSessionHasErrors('scelta');
        // Gli anni finiti non si toccano
        $this->scegli('anno_prima', 2025)->assertSessionHasErrors('anno');
        $this->assertSame(2026, $propria->fresh()->anno_validita);

        $this->scegli('anno_prima')->assertSessionHasNoErrors();
        $this->assertSame([2025, 2026], [$propria->fresh()->anno_validita, Tessera::withoutGlobalScopes()->findOrFail($altrui->id)->anno_validita]);
    }

    public function test_chi_rinnova_dal_sito_legge_l_anno_per_esteso(): void
    {
        $socio = $this->socio();
        $account = Account::factory()->collegatoASocio($socio)->create(['associazione_id' => $this->associazione->id]);
        $this->cambiaAnno();
        $rinnova = fn (): TestResponse => $this->actingAs($account, 'account')->post(route('pubblico.account.rinnova', $this->associazione));

        $this->quota($socio, ['data_pagamento' => '2026-10-19']);
        $rinnova()->assertSessionHas('success', 'La quota 2026/2027 risulta già pagata: la tessera per il 2026/2027 è stata emessa.');
        $rinnova()->assertSessionHas('warning', 'Il rinnovo non è disponibile: la tessera per il 2026/2027 risulta già emessa oppure il profilo socio non è attivo.');
    }
}
