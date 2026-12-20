<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\Riunione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Integrita\Regole\QuoteDoppie;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\CampagnaRinnoviService;
use App\Services\Rinnovi\RinnovoService;
use App\Services\Rinnovi\StoricoTesseramentoService;
use App\Services\Struttura\AssembleaService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 3 — discriminatore `categoria` sulle quote: una quota di
 * corso, carnet o centro estivo non emette la tessera, non attiva il socio
 * in attesa, non rende "in regola" e non conta per rinnovi, apertura anno,
 * campagna rinnovi, solleciti, quote doppie, assemblee, ammissione e
 * storico del tesseramento. Ogni caso ha il controllo con la quota
 * associativa, che si comporta come prima.
 */
class QuotaCategoriaTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create(['costo_tessera' => 30]);
        $this->attivaAsd($this->associazione);
    }

    private function socio(string $stato = Socio::STATO_ATTIVO): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => $stato,
            'email' => fake()->unique()->safeEmail(),
            'email_opt_out' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function quota(Socio $socio, string $categoria, array $attributi = []): Quota
    {
        return Quota::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'anno' => 2026,
            'importo' => 50,
            'data_scadenza' => '2026-12-31',
            'data_pagamento' => null,
            'stato' => Quota::STATO_DA_PAGARE,
            'tipo' => $categoria === Quota::CATEGORIA_ASSOCIATIVA ? 'Quota Associativa' : 'Corso di nuoto',
            'categoria' => $categoria,
        ]);
    }

    public function test_quota_creata_senza_categoria_e_associativa(): void
    {
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio()->id]);

        $this->assertSame(Quota::CATEGORIA_ASSOCIATIVA, $quota->categoria);
        $this->assertSame(Quota::CATEGORIA_ASSOCIATIVA, $quota->fresh()->categoria);
        $this->assertTrue($quota->fresh()->isAssociativa());
        $this->assertSame(1, Quota::query()->withoutGlobalScopes()->associative()->count());
    }

    public function test_pagamento_offline_di_un_corso_non_emette_la_tessera(): void
    {
        $socio = $this->socio();
        $corso = $this->quota($socio, Quota::CATEGORIA_CORSO);

        app(PaymentService::class)->registerOfflinePayment($corso, 'contanti', '2026-11-10');

        $this->assertNotNull($corso->fresh()->data_pagamento);
        $this->assertSame(0, Tessera::allTenants()->where('socio_id', $socio->id)->count());

        // Controllo: la quota associativa la emette, come prima
        $associativa = $this->quota($socio, Quota::CATEGORIA_ASSOCIATIVA);
        app(PaymentService::class)->registerOfflinePayment($associativa, 'contanti', '2026-11-10');
        $this->assertSame(1, Tessera::allTenants()->where('socio_id', $socio->id)->where('anno_validita', 2026)->count());
    }

    public function test_pagamento_online_di_carnet_non_attiva_il_socio_in_attesa(): void
    {
        PaymentGatewaySetting::factory()->create(['associazione_id' => $this->associazione->id, 'auto_attivazione_pagamento' => true]);
        $inAttesa = $this->socio(Socio::STATO_IN_ATTESA_DI_PAGAMENTO);
        $carnet = $this->quota($inAttesa, Quota::CATEGORIA_CARNET);

        $this->assertTrue(app(PaymentService::class)->onPaymentCompleted($carnet->id, $this->associazione->id, 'stripe', 'tx_carnet'));

        $this->assertNotNull($carnet->fresh()->data_pagamento);
        $this->assertSame(Socio::STATO_IN_ATTESA_DI_PAGAMENTO, $inAttesa->fresh()->stato);
        $this->assertSame(0, Tessera::allTenants()->where('socio_id', $inAttesa->id)->count());

        // Controllo: la quota associativa attiva il socio ed emette la tessera
        $associativa = $this->quota($inAttesa, Quota::CATEGORIA_ASSOCIATIVA);
        app(PaymentService::class)->onPaymentCompleted($associativa->id, $this->associazione->id, 'stripe', 'tx_quota');
        $this->assertSame(Socio::STATO_ATTIVO, $inAttesa->fresh()->stato);
        $this->assertSame(1, Tessera::allTenants()->where('socio_id', $inAttesa->id)->count());
    }

    public function test_pagamento_online_di_centro_estivo_non_rinnova_il_socio_attivo(): void
    {
        $socio = $this->socio();
        $estivo = $this->quota($socio, Quota::CATEGORIA_CENTRO_ESTIVO, ['anno' => 2027]);

        app(PaymentService::class)->onPaymentCompleted($estivo->id, $this->associazione->id, 'stripe', 'tx_estivo');

        $this->assertNotNull($estivo->fresh()->data_pagamento);
        $this->assertSame(0, Tessera::allTenants()->where('socio_id', $socio->id)->count());
        // Nessun contatore delle tessere toccato per l'anno della quota
        $this->assertSame(0, DB::table('tessera_counters')->where('associazione_id', $this->associazione->id)->count());
    }

    public function test_rinnovo_ignora_le_quote_dei_corsi(): void
    {
        $rinnovi = app(RinnovoService::class);
        $socio = $this->socio();
        $pagata = $this->quota($socio, Quota::CATEGORIA_CORSO, ['data_pagamento' => '2026-10-01', 'stato' => Quota::STATO_PAGATA]);

        // Un corso pagato non è la quota dell'anno pagata
        $this->assertFalse($rinnovi->quotaAnnoPagata($socio, 2026));

        // Una quota di corso aperta non viene riusata come quota di rinnovo
        $aperta = $this->quota($socio, Quota::CATEGORIA_CARNET);
        $quotaRinnovo = $rinnovi->quotaPerRinnovo($socio, 2026);
        $this->assertNotNull($quotaRinnovo);
        $this->assertNotContains($quotaRinnovo->id, [$pagata->id, $aperta->id]);
        $this->assertSame(Quota::CATEGORIA_ASSOCIATIVA, $quotaRinnovo->categoria);
        $this->assertSame(0, Tessera::allTenants()->where('socio_id', $socio->id)->count());

        // Una quota di corso aperta dell'anno prossimo non apre il rinnovo anticipato
        $altro = $this->socio();
        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $altro->id, 'anno_validita' => 2026]);
        $this->quota($altro, Quota::CATEGORIA_CORSO, ['anno' => 2027]);
        $this->assertSame(2026, $rinnovi->annoRinnovo($altro));

        // Controllo: con la quota associativa pagata il rinnovo non chiede pagamenti
        $this->quota($altro, Quota::CATEGORIA_ASSOCIATIVA, ['data_pagamento' => '2026-10-01', 'stato' => Quota::STATO_PAGATA]);
        $this->assertTrue($rinnovi->quotaAnnoPagata($altro, 2026));
        $this->quota($altro, Quota::CATEGORIA_ASSOCIATIVA, ['anno' => 2027]);
        $this->assertSame(2027, $rinnovi->annoRinnovo($altro));
    }

    public function test_apertura_anno_crea_la_quota_associativa_anche_a_chi_ha_un_corso(): void
    {
        $conCorso = $this->socio();
        $this->quota($conCorso, Quota::CATEGORIA_CORSO, ['anno' => 2027]);
        $conQuota = $this->socio();
        $this->quota($conQuota, Quota::CATEGORIA_ASSOCIATIVA, ['anno' => 2027]);

        $creati = app(AperturaAnnoService::class)->apri($this->associazione, 2027);

        $this->assertSame(1, $creati);
        $this->assertSame(1, Quota::allTenants()->where('socio_id', $conCorso->id)->where('anno', 2027)->associative()->count());
        $this->assertSame(1, Quota::allTenants()->where('socio_id', $conQuota->id)->where('anno', 2027)->count());
    }

    public function test_assemblea_non_considera_in_regola_chi_ha_pagato_solo_un_corso(): void
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addDays(10),
            'requisito_quota_pagata' => true,
        ]);
        $soloCorso = $this->socio();
        $this->quota($soloCorso, Quota::CATEGORIA_CORSO, ['data_pagamento' => '2026-10-01', 'stato' => Quota::STATO_PAGATA]);
        $inRegola = $this->socio();
        $this->quota($inRegola, Quota::CATEGORIA_ASSOCIATIVA, ['data_pagamento' => '2026-10-01', 'stato' => Quota::STATO_PAGATA]);

        app(AssembleaService::class)->generaAventiDiritto($riunione);

        $this->assertSame([$inRegola->id], $riunione->partecipanti()->pluck('socio_id')->all());
    }

    public function test_campagna_rinnovi_guarda_solo_la_quota_associativa(): void
    {
        $socio = $this->socio();
        $corso = $this->quota($socio, Quota::CATEGORIA_CORSO, ['data_pagamento' => '2026-10-01', 'stato' => Quota::STATO_PAGATA]);

        $riga = app(CampagnaRinnoviService::class)->sociDaRinnovare($this->associazione, 2026)->firstWhere('id', $socio->id);

        $this->assertNotNull($riga);
        $this->assertFalse($riga->getAttribute('campagna_pagata'));
        $this->assertNull($riga->getAttribute('quota_anno'));
        $this->assertNotSame($corso->id, $riga->getAttribute('quota_anno')?->id);

        // Controllo: la quota associativa pagata conta
        $this->quota($socio, Quota::CATEGORIA_ASSOCIATIVA, ['data_pagamento' => '2026-10-01', 'stato' => Quota::STATO_PAGATA]);
        $riga = app(CampagnaRinnoviService::class)->sociDaRinnovare($this->associazione, 2026)->firstWhere('id', $socio->id);
        $this->assertTrue($riga->getAttribute('campagna_pagata'));
    }

    public function test_quote_doppie_ignora_corsi_e_carnet(): void
    {
        $socio = $this->socio();
        $this->quota($socio, Quota::CATEGORIA_CARNET);
        $this->quota($socio, Quota::CATEGORIA_CARNET);
        $regola = new QuoteDoppie;

        $this->assertSame(0, $regola->query($this->associazione->id)->get()->count());
        $this->assertSame(0, $regola->ripara($this->associazione->id));
        $this->assertSame(2, Quota::allTenants()->where('socio_id', $socio->id)->count());

        // Controllo: due quote associative uguali sono doppie e una si ripara
        $this->quota($socio, Quota::CATEGORIA_ASSOCIATIVA);
        $this->quota($socio, Quota::CATEGORIA_ASSOCIATIVA);
        $this->assertSame(1, $regola->query($this->associazione->id)->get()->count());
        $this->assertSame(1, $regola->ripara($this->associazione->id));
        $this->assertSame(3, Quota::allTenants()->where('socio_id', $socio->id)->count());
    }

    public function test_solleciti_escludono_le_quote_dei_corsi(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $corsista = $this->socio();
        $corsista->forceFill(['cognome' => 'Corsistaunico'])->save();
        $associato = $this->socio();
        $associato->forceFill(['cognome' => 'Associatounico'])->save();
        $corso = $this->quota($corsista, Quota::CATEGORIA_CORSO);
        $associativa = $this->quota($associato, Quota::CATEGORIA_ASSOCIATIVA);

        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('solleciti-quote.index'))
            ->assertOk()
            ->assertDontSee('Corsistaunico')
            ->assertSee('Associatounico');

        $this->assertFalse(app(SollecitoQuoteService::class)->invia($corso));
        $this->assertTrue(app(SollecitoQuoteService::class)->invia($associativa));

        // Il sollecito in blocco salta la quota del corso
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('solleciti-quote.bulk'), ['quota_ids' => [$corso->id]])
            ->assertSessionHas('error', 'Nessuna quota sollecitabile tra quelle selezionate.');
    }

    public function test_ammissione_crea_la_quota_associativa_anche_con_un_corso_dell_anno(): void
    {
        $socio = $this->socio(Socio::STATO_IN_ATTESA);
        $this->quota($socio, Quota::CATEGORIA_CORSO);
        $servizio = new class(app(PaymentService::class)) extends ApprovazioneIscrizioneService
        {
            public function crea(Socio $socio): ?Quota
            {
                return $this->creaQuotaAmmissione($socio);
            }
        };

        $quota = $servizio->crea($socio);

        $this->assertNotNull($quota);
        $this->assertSame(Quota::CATEGORIA_ASSOCIATIVA, $quota->categoria);
        // Controllo: con la quota associativa già presente non ne crea un'altra
        $this->assertNull($servizio->crea($socio));
    }

    public function test_storico_del_tesseramento_mostra_solo_le_quote_associative(): void
    {
        $socio = $this->socio();
        $this->quota($socio, Quota::CATEGORIA_CORSO, ['anno' => 2025]);
        $associativa = $this->quota($socio, Quota::CATEGORIA_ASSOCIATIVA);

        $timeline = app(StoricoTesseramentoService::class)->timeline($socio);

        $this->assertSame([2026], $timeline->pluck('anno')->all());
        $this->assertSame([$associativa->id], $timeline->first()['quote']->pluck('id')->all());
    }

    public function test_prima_nota_registra_i_corsi_in_una_categoria_propria(): void
    {
        $socio = $this->socio();
        $corso = $this->quota($socio, Quota::CATEGORIA_CORSO, ['data_pagamento' => '2026-11-10', 'stato' => Quota::STATO_PAGATA, 'metodo_pagamento' => 'contanti']);
        $associativa = $this->quota($socio, Quota::CATEGORIA_ASSOCIATIVA, ['data_pagamento' => '2026-11-10', 'stato' => Quota::STATO_PAGATA, 'metodo_pagamento' => 'contanti']);
        $primaNota = app(PrimaNotaService::class);

        $movCorso = $primaNota->registraIncassoQuotaBestEffort($corso->id);
        $movQuota = $primaNota->registraIncassoQuotaBestEffort($associativa->id);

        $this->assertSame(PrimaNotaService::CATEGORIA_CORSI, CategoriaMovimento::allTenants()->find($movCorso?->categoria_id)?->nome);
        $this->assertSame('Corso di nuoto — '.trim($socio->cognome.' '.$socio->nome), $movCorso?->descrizione);
        $this->assertSame(PrimaNotaService::CATEGORIA_QUOTE, CategoriaMovimento::allTenants()->find($movQuota?->categoria_id)?->nome);
        $this->assertStringStartsWith('Quota 2026', (string) $movQuota?->descrizione);
        $this->assertSame(2, Movimento::allTenants()->count());
    }

    public function test_senza_modalita_asd_le_quote_associative_funzionano_come_prima(): void
    {
        $associazione = Associazione::factory()->create(['costo_tessera' => 30]);
        PaymentGatewaySetting::factory()->create(['associazione_id' => $associazione->id, 'auto_attivazione_pagamento' => true]);
        $inAttesa = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);
        $attivo = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $q1 = Quota::factory()->create(['associazione_id' => $associazione->id, 'socio_id' => $inAttesa->id, 'anno' => 2026, 'data_pagamento' => null]);
        $q2 = Quota::factory()->create(['associazione_id' => $associazione->id, 'socio_id' => $attivo->id, 'anno' => 2026, 'data_pagamento' => null]);

        app(PaymentService::class)->onPaymentCompleted($q1->id, $associazione->id, 'stripe', 'tx_1');
        app(PaymentService::class)->registerOfflinePayment($q2, 'contanti', '2026-11-10');

        $this->assertFalse($associazione->asd()->attiva);
        $this->assertSame(Socio::STATO_ATTIVO, $inAttesa->fresh()->stato);
        $this->assertSame(1, Tessera::allTenants()->where('socio_id', $inAttesa->id)->count());
        $this->assertSame(1, Tessera::allTenants()->where('socio_id', $attivo->id)->where('anno_validita', 2026)->count());
        $this->assertTrue(app(RinnovoService::class)->quotaAnnoPagata($attivo, 2026));
        $this->assertSame(PrimaNotaService::CATEGORIA_QUOTE, Movimento::allTenants()->where('origine_id', $q2->id)->first()?->categoria?->nome);
    }
}
