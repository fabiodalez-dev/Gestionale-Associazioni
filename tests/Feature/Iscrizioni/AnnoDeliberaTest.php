<?php

namespace Tests\Feature\Iscrizioni;

use App\Models\Associazione;
use App\Models\CandidatoSeduta;
use App\Models\Chiusura;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\RiduzioneQuota;
use App\Models\Riunione;
use App\Models\SedutaAmmissione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Esportazione\MappaDati;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Iscrizioni\SedutaAmmissioni;
use App\Services\Pagamenti\PaymentService;
use App\Services\Tessere\AnnoSociale;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Delibera di ammissione di un anno sociale già finito: per quale anno nascono quota e tessera (#268). */
class AnnoDeliberaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Riunione $riunione;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('media_private');
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['costo_tessera' => 40]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->syncRoles(['admin_associazione']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** L'esempio della segnalazione: anno dal 15 ottobre, delibera del 10, registrata il 17. */
    private function annoDalQuindiciOttobre(): void
    {
        $this->travelTo('2026-10-17 10:00:00');
        $this->tesseramento(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE, 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10]);
        $this->riunione('2026-10-10 21:00:00');
    }

    /** Anno solare: delibera del 30 dicembre registrata il 5 gennaio. */
    private function annoSolare(): void
    {
        $this->travelTo('2027-01-05 10:00:00');
        $this->riunione('2026-12-30 21:00:00');
    }

    /** @param  array<string, mixed>  $dati */
    private function tesseramento(array $dati): void
    {
        $this->associazione->tesseramento()->aggiorna($dati);
    }

    private function riunione(string $quando): void
    {
        $this->riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Riunione::STATO_SVOLTA, 'data_ora' => $quando, 'odg' => [['punto' => 'Varie']]]);
    }

    /** @param  array<string, mixed>  $dati */
    private function domanda(string $cognome = 'Alfa', array $dati = []): RichiestaIscrizione
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => $cognome, 'stato' => Socio::STATO_IN_ATTESA]);

        return RichiestaIscrizione::factory()->conSocio($socio)->create($dati + ['associazione_id' => $this->associazione->id, 'dati_form' => ['nome' => 'Ada', 'cognome' => $cognome], 'created_at' => '2026-09-01 10:00:00']);
    }

    /**
     * @param  list<RichiestaIscrizione>  $domande
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function delibera(array $domande, array $dati = []): array
    {
        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $this->riunione->id, 'richieste' => array_map(fn ($d) => $d->id, $domande)]);
        $candidati = CandidatoSeduta::query()->whereIn('richiesta_id', array_map(fn ($d) => $d->id, $domande))->pluck('id');

        return $dati + ['delibera_numero' => '7', 'delibera_data' => $this->riunione->data_ora->toDateString(), 'favorevoli' => 5, 'contrari' => 0, 'astenuti' => 0,
            'genera_tessera' => '1', 'genera_quota' => '1', 'candidati' => $candidati->mapWithKeys(fn (string $id) => [$id => ['esito' => 'ammesso']])->all()];
    }

    /**
     * @param  list<RichiestaIscrizione>  $domande
     * @param  array<string, mixed>  $dati
     */
    private function registra(array $domande, array $dati = []): TestResponse
    {
        return $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera($domande, $dati));
    }

    /** @param  array<string, mixed>  $dati */
    private function approva(RichiestaIscrizione $domanda, array $dati = []): TestResponse
    {
        return $this->post(route('richieste-iscrizione.approva', $domanda), $dati + ['genera_tessera' => '1', 'genera_quota' => '1', 'delibera_numero' => '7', 'delibera_data' => $this->riunione->data_ora->toDateString()]);
    }

    /** @param  array{int, string, int, string}  $attesi  anno e scadenza della quota, anno e scadenza della tessera */
    private function assertQuotaETessera(RichiestaIscrizione $domanda, array $attesi): void
    {
        $socio = $domanda->fresh()->socio;
        $quota = Quota::query()->where('socio_id', $socio->id)->sole();
        $tessera = Tessera::query()->where('socio_id', $socio->id)->sole();
        $this->assertSame($attesi, [$quota->anno, $quota->data_scadenza->toDateString(), $tessera->anno_validita, $tessera->data_scadenza->toDateString()]);
        $this->assertSame($this->riunione->data_ora->toDateString(), $socio->data_iscrizione->toDateString());
        $this->assertNotSame(Quota::STATO_SCADUTA, $quota->statoCalcolato());
    }

    /** L'avviso com'è nella pagina: nascosto o no, e l'anno scelto. */
    private function avviso(string $pagina): string
    {
        $this->assertSame(1, preg_match('/<fieldset[^>]*data-anno-delibera.*?<\/fieldset>/s', $pagina, $trovato));

        return $trovato[0];
    }

    private function nascosto(string $avviso): bool
    {
        return preg_match('/^<fieldset[^>]*\shidden/', $avviso) === 1;
    }

    /** @return array<string, array{string, array<string, mixed>, array{int, string, int, string}}> */
    public static function scelte(): array
    {
        return [
            'dal 15 ottobre, anno in corso' => ['annoDalQuindiciOttobre', ['anno_tesseramento' => 2026], [2026, '2027-10-14', 2026, '2027-10-14']],
            'dal 15 ottobre, anno finito' => ['annoDalQuindiciOttobre', ['anno_tesseramento' => 2025, 'quota_scadenza' => '2026-11-30'], [2025, '2026-11-30', 2025, '2026-10-14']],
            'solare, anno in corso' => ['annoSolare', ['anno_tesseramento' => 2027], [2027, '2027-12-31', 2027, '2027-12-31']],
            'solare, anno finito' => ['annoSolare', ['anno_tesseramento' => 2026, 'quota_scadenza' => '2027-01-05'], [2026, '2027-01-05', 2026, '2026-12-31']],
        ];
    }

    /**
     * @param  array<string, mixed>  $scelta
     * @param  array{int, string, int, string}  $attesi
     */
    #[DataProvider('scelte')]
    public function test_la_seduta_crea_quota_e_tessera_per_l_anno_scelto(string $caso, array $scelta, array $attesi): void
    {
        $this->{$caso}();
        $domanda = $this->domanda();

        $this->registra([$domanda], $scelta)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertQuotaETessera($domanda, $attesi);
        $seduta = SedutaAmmissione::query()->sole();
        $this->assertSame([$scelta['anno_tesseramento'], $scelta['quota_scadenza'] ?? null], [$seduta->anno_tesseramento, $seduta->quota_scadenza?->toDateString()]);
    }

    /**
     * @param  array<string, mixed>  $scelta
     * @param  array{int, string, int, string}  $attesi
     */
    #[DataProvider('scelte')]
    public function test_l_approvazione_singola_crea_quota_e_tessera_per_l_anno_scelto(string $caso, array $scelta, array $attesi): void
    {
        $this->{$caso}();
        $domanda = $this->domanda();

        $this->approva($domanda, $scelta)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertQuotaETessera($domanda, $attesi);
    }

    public function test_anche_per_le_domande_su_carta(): void
    {
        $this->annoDalQuindiciOttobre();
        $schede = Socio::factory()->count(2)->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_IN_ATTESA]);
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => $schede->mapWithKeys(fn (Socio $s) => [$s->id => '2026-10-01'])->all()])->assertSessionHas('success');
        [$inSeduta, $singola] = RichiestaIscrizione::query()->get()->all();
        $scelta = ['anno_tesseramento' => 2025, 'quota_scadenza' => '2026-11-30'];

        $this->registra([$inSeduta], $scelta)->assertSessionHasNoErrors();
        $this->approva($singola, $scelta)->assertSessionHasNoErrors();

        $this->assertQuotaETessera($inSeduta, [2025, '2026-11-30', 2025, '2026-10-14']);
        $this->assertQuotaETessera($singola, [2025, '2026-11-30', 2025, '2026-10-14']);
    }

    public function test_la_pagina_della_seduta_avvisa_solo_se_gli_anni_sono_diversi(): void
    {
        $this->annoDalQuindiciOttobre();
        $this->delibera([$this->domanda()]);
        $pagina = $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()
            ->assertSee('Genera la quota associativa 2026/2027, da pagare')
            ->assertSee('assets/js/anno-delibera.js')->assertSee('max="2026-10-17"', false)->getContent();
        $avviso = $this->avviso($pagina);
        $this->assertFalse($this->nascosto($avviso));
        $testo = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($avviso), ENT_QUOTES));
        $this->assertStringContainsString('era ancora in corso l\'anno sociale 2025/2026, oggi l\'anno sociale 2026/2027', $testo);
        $this->assertStringContainsString('Se scegli 2025/2026 la tessera nasce già scaduta e per l\'anno sociale 2026/2027 servirà un\'altra quota.', $testo);
        // In partenza vale l'anno in corso, e la scadenza non si chiede
        $this->assertMatchesRegularExpression('/value="2026" id="annoInCorso"\s+checked/', $avviso);
        $this->assertMatchesRegularExpression('/id="quotaScadenza"(?![^>]*\srequired)[^>]*>/', $pagina);
        $this->assertStringContainsString('Se la lasci vuota: la fine dell&#039;anno della quota.', $pagina);
        $this->assertStringContainsString('data-in-corso="2026" data-inizio="10-15"', $avviso);

        // Stessa riunione, ma dentro l'anno in corso: non compare niente
        $this->riunione->update(['data_ora' => '2026-10-15 21:00:00']);
        $avviso = $this->avviso($this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->getContent());
        $this->assertTrue($this->nascosto($avviso));
        $this->assertSame(2, preg_match_all('/<input[^>]*\sdisabled/', $avviso));
    }

    public function test_la_finestra_dell_approvazione_avvisa_dopo_una_data_dell_anno_finito(): void
    {
        $this->annoSolare();
        $domanda = $this->domanda();
        $avviso = $this->avviso($this->get(route('richieste-iscrizione.index'))->assertOk()
            ->assertSee('Genera la quota associativa 2027 (da pagare)')->assertSee('Genera subito la tessera 2027')
            ->assertSee('assets/js/anno-delibera.js')->assertSee('max="2027-01-05"', false)->getContent());
        $this->assertTrue($this->nascosto($avviso));

        // La scadenza manca: si torna alla pagina con la scelta ancora fatta
        $avviso = $this->avviso($pagina = $this->from(route('richieste-iscrizione.index'))->followingRedirects()->approva($domanda, ['anno_tesseramento' => 2026])->assertOk()->assertSee('Genera la quota associativa 2026 (da pagare)')->getContent());
        $this->assertFalse($this->nascosto($avviso));
        $this->assertMatchesRegularExpression('/value="2026" id="annoFinito"\s+checked/', $avviso);
        $this->assertStringContainsString('Scrivi entro quando va pagata la quota.', $pagina);
        $this->assertMatchesRegularExpression('/id="quotaScadenza"[^>]*\srequired/', $pagina);
        $this->assertMatchesRegularExpression('/data-scadenza-regola\s+hidden/', $pagina);
    }

    public function test_con_la_tessera_che_dura_un_anno_non_si_dice_che_nasce_scaduta(): void
    {
        $this->annoSolare();
        $this->tesseramento(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_ANNUALE]);
        $this->delibera([$this->domanda()]);

        $avviso = $this->avviso($this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->getContent());

        $this->assertFalse($this->nascosto($avviso));
        $this->assertStringNotContainsString('già scaduta', $avviso);
    }

    public function test_la_seduta_registrata_dice_per_quale_anno_sono_quota_e_tessera(): void
    {
        $this->annoSolare();
        $this->registra([$this->domanda()], ['anno_tesseramento' => 2026, 'quota_scadenza' => '2027-01-31']);

        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertSee('Quota e tessera per l\'anno 2026, quota da pagare entro il 31/01/2027.');
    }

    public function test_un_esito_riprovato_dopo_il_cambio_d_anno_usa_la_scelta_salvata(): void
    {
        $this->annoDalQuindiciOttobre();
        $domande = [$this->domanda('Alfa'), $this->domanda('Beta')];
        $vero = app(ApprovazioneIscrizioneService::class);
        $guasto = Mockery::mock(ApprovazioneIscrizioneService::class);
        $guasto->shouldReceive('approva')->andThrow(new RuntimeException('Prova'));
        $this->app->instance(ApprovazioneIscrizioneService::class, $guasto);
        $this->registra($domande, ['anno_tesseramento' => 2025, 'quota_scadenza' => '2027-12-01'])->assertSessionHasNoErrors();
        $this->assertSame(0, Quota::query()->count());

        // Un anno dopo: per la data di oggi sarebbe il 2027/2028
        $this->travelTo('2027-10-20 10:00:00');
        $this->app->instance(ApprovazioneIscrizioneService::class, $vero);
        $this->post(route('riunioni.ammissioni.prosegui', $this->riunione), ['riprova' => 1])->assertSessionHas('success');

        foreach ($domande as $domanda) {
            $this->assertQuotaETessera($domanda, [2025, '2027-12-01', 2025, '2026-10-14']);
        }
    }

    public function test_anche_senza_scelta_l_anno_resta_quello_della_registrazione(): void
    {
        $this->travelTo('2026-12-30 10:00:00');
        $this->riunione('2026-12-29 21:00:00');
        $domande = [$this->domanda('Alfa'), $this->domanda('Beta')];
        $servizio = app(SedutaAmmissioni::class);
        $servizio->registra($this->riunione, ['anno_tesseramento' => 2026] + $this->delibera($domande), $this->admin);
        $seduta = $this->riunione->sedutaAmmissione;
        // Tempo finito dopo la prima domanda
        $servizio->prosegui($seduta, $this->admin, false, 0);
        $this->assertSame('2026-12-31', Quota::query()->sole()->data_scadenza->toDateString());

        $this->travelTo('2027-01-05 10:00:00');
        $this->post(route('riunioni.ammissioni.prosegui', $this->riunione))->assertSessionHas('success');

        // La quota del 2026 scadrebbe il 31 dicembre: nasce da pagare entro oggi, non già scaduta
        $this->assertSame([2026, 2026], Quota::query()->pluck('anno')->all());
        $this->assertEqualsCanonicalizing(['2026-12-31', '2027-01-05'], Quota::query()->get()->map(fn (Quota $q) => $q->data_scadenza->toDateString())->all());
        $this->assertSame([2026, 2026], Tessera::query()->pluck('anno_validita')->all());
    }

    public function test_la_delibera_dell_anno_in_corso_salva_l_anno_da_sola(): void
    {
        $this->travelTo('2026-10-17 10:00:00');
        $this->riunione('2026-10-10 21:00:00');

        $this->registra([$domanda = $this->domanda()])->assertSessionHasNoErrors();

        $this->assertSame([2026, null], [SedutaAmmissione::query()->sole()->anno_tesseramento, SedutaAmmissione::query()->sole()->quota_scadenza]);
        $this->assertQuotaETessera($domanda, [2026, '2026-12-31', 2026, '2026-12-31']);
    }

    public function test_le_sedute_registrate_prima_dell_aggiornamento_usano_l_anno_in_corso(): void
    {
        $this->annoDalQuindiciOttobre();
        $domanda = $this->domanda();
        app(SedutaAmmissioni::class)->registra($this->riunione, $this->delibera([$domanda]), $this->admin);
        $this->assertNull(SedutaAmmissione::query()->sole()->anno_tesseramento);
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertDontSee('Quota e tessera per');

        $this->post(route('riunioni.ammissioni.prosegui', $this->riunione))->assertSessionHas('success');

        $this->assertQuotaETessera($domanda, [2026, '2027-10-14', 2026, '2027-10-14']);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function rifiutati(): array
    {
        return [
            'anno estraneo' => [['anno_tesseramento' => 2024, 'quota_scadenza' => '2026-11-30'], 'anno_tesseramento'],
            'anno futuro' => [['anno_tesseramento' => 2027, 'quota_scadenza' => '2026-11-30'], 'anno_tesseramento'],
            'anno non scritto' => [[], 'anno_tesseramento'],
            'anno non valido' => [['anno_tesseramento' => ['2025'], 'quota_scadenza' => '2026-11-30'], 'anno_tesseramento'],
            'scadenza mancante' => [['anno_tesseramento' => 2025], 'quota_scadenza'],
            'scadenza passata' => [['anno_tesseramento' => 2025, 'quota_scadenza' => '2026-10-16'], 'quota_scadenza'],
            'scadenza non valida' => [['anno_tesseramento' => 2025, 'quota_scadenza' => 'domani'], 'quota_scadenza'],
            'delibera futura' => [['delibera_data' => '2026-10-18'], 'delibera_data'],
        ];
    }

    /** @param  array<string, mixed>  $dati */
    #[DataProvider('rifiutati')]
    public function test_il_server_rifiuta_le_scelte_sbagliate_nella_seduta(array $dati, string $campo): void
    {
        $this->annoDalQuindiciOttobre();
        $domanda = $this->domanda();

        $this->registra([$domanda], $dati)->assertSessionHasErrors($campo);

        $this->assertTrue($domanda->fresh()->isInAttesa());
        $this->assertNull(SedutaAmmissione::query()->sole()->registrata_at);
    }

    /** @param  array<string, mixed>  $dati */
    #[DataProvider('rifiutati')]
    public function test_il_server_rifiuta_le_scelte_sbagliate_nell_approvazione_singola(array $dati, string $campo): void
    {
        $this->annoDalQuindiciOttobre();
        $domanda = $this->domanda();

        $this->approva($domanda, $dati)->assertSessionHasErrors($campo);

        $this->assertTrue($domanda->fresh()->isInAttesa());
        $this->assertSame([0, 0], [Quota::query()->count(), Tessera::query()->count()]);
    }

    public function test_i_messaggi_degli_errori_dicono_che_cosa_fare(): void
    {
        $this->annoDalQuindiciOttobre();
        $domanda = $this->domanda();

        $this->approva($domanda)->assertSessionHasErrors(['anno_tesseramento' => 'La delibera è di un anno già finito: scegli per quale anno creare quota e tessera.']);
        $this->approva($domanda, ['anno_tesseramento' => 2020])->assertSessionHasErrors(['anno_tesseramento' => 'Scegli fra l\'anno della delibera e quello in corso.']);
        $this->approva($domanda, ['anno_tesseramento' => 2025, 'quota_scadenza' => '2026-10-16'])->assertSessionHasErrors(['quota_scadenza' => 'La scadenza della quota deve essere una data da oggi in poi.']);
        $this->approva($domanda, ['delibera_data' => '2026-10-18'])->assertSessionHasErrors(['delibera_data' => 'La data della delibera non può essere futura.']);
    }

    public function test_senza_quota_la_scadenza_non_si_chiede_e_senza_niente_neanche_l_anno(): void
    {
        $this->annoDalQuindiciOttobre();
        $this->approva($soloTessera = $this->domanda('Alfa'), ['genera_quota' => '0', 'anno_tesseramento' => 2025])->assertSessionHasNoErrors();
        $this->approva($niente = $this->domanda('Beta'), ['genera_quota' => '0', 'genera_tessera' => '0'])->assertSessionHasNoErrors();

        $this->assertTrue($niente->fresh()->isApprovata());
        $this->assertSame(0, Quota::query()->count());
        $this->assertSame([$soloTessera->fresh()->socio_id, 2025], [Tessera::query()->sole()->socio_id, Tessera::query()->sole()->anno_validita]);
    }

    public function test_per_l_anno_in_corso_la_scadenza_e_facoltativa(): void
    {
        $this->annoDalQuindiciOttobre();

        $this->registra([$domanda = $this->domanda()], ['anno_tesseramento' => 2026, 'quota_scadenza' => '2026-10-20'])->assertSessionHasNoErrors();

        $this->assertQuotaETessera($domanda, [2026, '2026-10-20', 2026, '2027-10-14']);
        $this->assertSame('2026-10-20', SedutaAmmissione::query()->sole()->quota_scadenza?->toDateString());
        $this->approva($altra = $this->domanda('Beta'), ['anno_tesseramento' => 2026, 'quota_scadenza' => ''])->assertSessionHasNoErrors();
        $this->assertQuotaETessera($altra, [2026, '2027-10-14', 2026, '2027-10-14']);
    }

    public function test_il_termine_dell_associazione_parte_dalla_delibera(): void
    {
        $this->annoDalQuindiciOttobre();
        $this->tesseramento(['quota_giorni_ammissione' => 30]);
        $this->riunione->update(['data_ora' => '2026-10-16 21:00:00']);
        $this->registra([$seduta = $this->domanda()])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertQuotaETessera($seduta, [2026, '2026-11-15', 2026, '2027-10-14']);

        // Senza data della delibera si conta da oggi, il 17
        $this->approva($singola = $this->domanda('Beta'), ['delibera_numero' => null, 'delibera_data' => null])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-16', Quota::query()->where('socio_id', $singola->fresh()->socio_id)->sole()->data_scadenza->toDateString());
        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertSee('30 giorni dalla delibera');
    }

    public function test_la_scadenza_scritta_a_mano_in_un_giorno_chiuso_resta_con_un_avviso(): void
    {
        $this->annoDalQuindiciOttobre();
        Chiusura::create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Inventario', 'dal' => '2026-11-20', 'al' => '2026-11-20']);
        $this->approva($a = $this->domanda(), ['anno_tesseramento' => 2026, 'quota_scadenza' => '2026-11-20'])->assertSessionHas('success')->assertSessionHas('warning');
        $this->assertQuotaETessera($a, [2026, '2026-11-20', 2026, '2027-10-14']);
        $this->registra([$this->domanda('Beta')], ['anno_tesseramento' => 2026, 'quota_scadenza' => '2026-11-20'])->assertSessionHas('success')->assertSessionHas('warning');
    }

    public function test_la_riduzione_ad_anno_iniziato_segue_l_anno_scelto(): void
    {
        $this->annoDalQuindiciOttobre();
        RiduzioneQuota::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Anno iniziato', 'tipo' => RiduzioneQuota::INGRESSO, 'parametri' => ['dal_mese' => 4], 'percentuale' => 50]);
        [$finito, $inCorso] = [$this->domanda('Alfa'), $this->domanda('Beta')];
        $this->approva($finito, ['anno_tesseramento' => 2025, 'quota_scadenza' => '2026-11-30'])->assertSessionHasNoErrors();
        $this->registra([$inCorso], ['anno_tesseramento' => 2026])->assertSessionHasNoErrors();

        // Il 10 ottobre il 2025/2026 era quasi finito; per il 2026/2027 si paga tutto l'anno
        $quota = fn (RichiestaIscrizione $d): array => Quota::query()->where('socio_id', $d->fresh()->socio_id)->sole()->only(['anno', 'importo', 'riduzione_motivo']);
        $this->assertEquals(['anno' => 2025, 'importo' => '20.00', 'riduzione_motivo' => 'Anno iniziato'], $quota($finito));
        $this->assertEquals(['anno' => 2026, 'importo' => '40.00', 'riduzione_motivo' => null], $quota($inCorso));
    }

    public function test_la_quota_che_esiste_gia_per_l_anno_scelto_non_si_crea_di_nuovo(): void
    {
        $this->annoSolare();
        $domanda = $this->domanda();
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $domanda->socio_id, 'anno' => 2026]);

        $this->approva($domanda, ['anno_tesseramento' => 2026, 'quota_scadenza' => '2027-02-28'])->assertSessionHasNoErrors();

        $this->assertSame(2026, Quota::query()->sole()->anno);
    }

    public function test_anno_della_delibera_e_anno_in_corso(): void
    {
        $this->annoDalQuindiciOttobre();
        $anno = AnnoSociale::per($this->associazione->fresh());

        $this->assertSame(2026, $anno->inCorso());
        $this->assertSame([2025, 2026, 2024], [$anno->dellaDelibera('2026-10-14'), $anno->dellaDelibera('2026-10-15'), $anno->dellaDelibera('2025-10-14')]);
        // Mancante, non valida o futura: non c'è un anno finito da proporre
        $this->assertSame([2026, 2026, 2026, 2026], [$anno->dellaDelibera(null), $anno->dellaDelibera('ieri'), $anno->dellaDelibera(['2026-10-14']), $anno->dellaDelibera('2028-01-01')]);

        // Il 1° gennaio comincia a mezzanotte in Italia, un'ora prima che in UTC
        $this->travelTo('2026-12-31 23:30:00');
        $this->assertSame(2027, AnnoSociale::per(null)->inCorso());
        $this->assertSame([2026, 2027], [AnnoSociale::per(null)->dellaDelibera('2026-12-31'), AnnoSociale::per(null)->dellaDelibera('2027-01-01')]);
    }

    public function test_la_scadenza_indicata_vale_per_la_quota_ma_mai_prima_di_oggi(): void
    {
        $this->annoSolare();
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $scadenza = fn (int $anno, ?string $data): string => PaymentService::createQuotaForSocio($socio, 40, anno: $anno, scadenza: $data)->data_scadenza->toDateString();

        $this->assertSame(['2027-02-28', '2027-01-05', '2027-01-05', '2027-12-31'], [$scadenza(2026, '2027-02-28'), $scadenza(2026, '2027-01-02'), $scadenza(2026, null), $scadenza(2027, null)]);
    }

    public function test_la_scelta_e_nelle_colonne_nuove_nell_esportazione_e_nel_registro_modifiche(): void
    {
        $this->assertTrue(Schema::hasColumns('sedute_ammissione', ['anno_tesseramento', 'quota_scadenza']));
        $this->annoSolare();
        $this->registra([$this->domanda()], ['anno_tesseramento' => 2026, 'quota_scadenza' => '2027-01-31'])->assertSessionHasNoErrors();

        $riga = app(MappaDati::class)->riga('sedute_ammissione', DB::table('sedute_ammissione')->sole());
        $this->assertSame([2026, '2027-01-31'], [(int) $riga['anno_tesseramento'], substr((string) $riga['quota_scadenza'], 0, 10)]);
        $registrata = Activity::query()->where('subject_type', (new SedutaAmmissione)->getMorphClass())->get()
            ->contains(fn (Activity $a): bool => str_contains((string) json_encode($a), '"anno_tesseramento":2026'));
        $this->assertTrue($registrata, 'La scelta dell\'anno resta nel registro modifiche.');
    }
}
