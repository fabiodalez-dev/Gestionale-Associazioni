<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Pagamenti\PaymentService;
use App\Services\Rinnovi\RinnovoService;
use App\Services\Soci\TesseraAutomaticaService;
use App\Services\Tessere\TesseraIssuer;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 2 — tesseramento a stagione sportiva: tessere e quote
 * dell'anno in cui comincia la stagione, con scadenza a fine stagione.
 * Le associazioni ad anno solare (e quelle con la modalità spenta)
 * restano come prima.
 */
class StagioneTesseramentoTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-10-15 10:00:00');

        $this->associazione = Associazione::factory()->create(['costo_tessera' => 30]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function aStagione(int $mese = 9): void
    {
        $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => $mese]);
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_STAGIONE]);
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id] + $attributi);
    }

    public function test_tessera_emessa_a_ottobre_scade_a_fine_agosto(): void
    {
        $this->aStagione();
        $socio = $this->socio();

        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);

        $this->assertNotNull($tessera);
        $this->assertSame(2026, $tessera->anno_validita);
        $this->assertSame('2027-08-31', $tessera->data_scadenza->toDateString());
        $this->assertSame(Tessera::TIPO_SCADENZA_STAGIONE, $tessera->tipo_scadenza);
        $this->assertStringStartsWith('2026', $tessera->numero_tessera);
    }

    public function test_a_marzo_l_anno_sociale_e_ancora_quello_della_stagione_in_corso(): void
    {
        $this->aStagione();
        Carbon::setTestNow('2027-03-10');
        $socio = $this->socio();

        $tessera = app(TesseraIssuer::class)->emetti($socio);

        $this->assertSame(2026, $tessera->anno_validita);
        $this->assertSame('2027-08-31', $tessera->data_scadenza->toDateString());
        $this->assertSame('2026-08-31', app(TesseraIssuer::class)->calcolaScadenza(Tessera::TIPO_SCADENZA_STAGIONE, 2025, now(), $this->associazione)->toDateString());
    }

    public function test_rinnovo_e_quota_seguono_la_stagione(): void
    {
        $this->aStagione();
        $socio = $this->socio();
        $rinnovi = app(RinnovoService::class);

        $this->assertSame(2026, $rinnovi->annoCorrente($socio));
        $this->assertSame(2026, $rinnovi->annoRinnovo($socio));

        $quota = $rinnovi->quotaPerRinnovo($socio);

        $this->assertNotNull($quota);
        $this->assertSame(2026, $quota->anno);
        $this->assertSame('2027-08-31', $quota->data_scadenza->toDateString());

        $quotaManuale = PaymentService::createQuotaForSocio($socio, 10.0, anno: 2027);
        $this->assertSame('2028-08-31', $quotaManuale->data_scadenza->toDateString());
    }

    public function test_conferma_pagamento_della_preiscrizione_usa_la_stagione(): void
    {
        $this->aStagione();
        $socio = $this->socio(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);

        $this->actingAs($this->admin)
            ->post(route('soci.conferma-pagamento', $socio), ['importo' => '30', 'metodo' => 'contanti'])
            ->assertSessionHasNoErrors();

        $quota = Quota::query()->where('socio_id', $socio->id)->firstOrFail();
        $this->assertSame(2026, $quota->anno);
        $this->assertSame('2027-08-31', $quota->data_scadenza->toDateString());

        $tessera = Tessera::query()->where('socio_id', $socio->id)->firstOrFail();
        $this->assertSame(2026, $tessera->anno_validita);
        $this->assertSame('2027-08-31', $tessera->data_scadenza->toDateString());
    }

    public function test_apri_anno_propone_la_prossima_stagione(): void
    {
        $this->aStagione();
        $this->socio();

        $this->actingAs($this->admin)->get(route('apertura-anno.index'))
            ->assertOk()
            ->assertViewHas('anno', 2027)
            ->assertSee('Apri la stagione 2027/28');

        $this->actingAs($this->admin)->post(route('apertura-anno.genera'), ['anno' => 2027])
            ->assertSessionHas('success', 'Stagione 2027/28 aperta: generate 1 quote per i soci attivi.');

        $quota = Quota::query()->where('anno', 2027)->firstOrFail();
        $this->assertSame('2028-08-31', $quota->data_scadenza->toDateString());
    }

    public function test_pagine_con_l_etichetta_della_stagione(): void
    {
        $this->aStagione();
        $socio = $this->socio();
        app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);

        $this->actingAs($this->admin)->get(route('tessere.index'))
            ->assertOk()
            ->assertViewHas('anno', 2026)
            ->assertSee('Genera Tessere 2026/27')
            ->assertSee('value="2027-08-31"', false);
        $this->actingAs($this->admin)->get(route('campagna-rinnovi.index'))
            ->assertOk()
            ->assertSee('Campagna rinnovi 2026/27');
        $this->actingAs($this->admin)->get(route('quote.index'))->assertOk();
        $this->actingAs($this->admin)->get('/dashboard')->assertOk();
    }

    public function test_associazione_ad_anno_solare_invariata(): void
    {
        // Modalità ASD accesa ma tesseramento a calendario solare
        $this->attivaAsd($this->associazione);
        $socio = $this->socio();

        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);
        $quota = PaymentService::createQuotaForSocio($socio, 10.0);

        $this->assertSame(2026, $tessera->anno_validita);
        $this->assertSame('2026-12-31', $tessera->data_scadenza->toDateString());
        $this->assertSame(Tessera::TIPO_SCADENZA_SOLARE, $tessera->tipo_scadenza);
        $this->assertSame(2026, $quota->anno);
        $this->assertSame('2026-12-31', $quota->data_scadenza->toDateString());

        $this->actingAs($this->admin)->get(route('apertura-anno.index'))
            ->assertOk()
            ->assertViewHas('anno', 2027)
            ->assertSee('Apri anno sociale 2027');
    }

    public function test_spenta_la_modalita_la_stagione_salvata_vale_come_anno_solare(): void
    {
        $this->aStagione();
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $socio = $this->socio();

        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);

        $this->assertSame(Tessera::TIPO_SCADENZA_SOLARE, $tessera->tipo_scadenza);
        $this->assertSame('2026-12-31', $tessera->data_scadenza->toDateString());
    }

    public function test_la_stagione_si_sceglie_solo_con_la_modalita_asd(): void
    {
        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'tesseramento']))
            ->assertOk()
            ->assertDontSee('value="stagione"', false);
        $this->actingAs($this->admin)
            ->post(route('configurazioni.tesseramento'), ['tipo_scadenza_default' => 'stagione', 'giorni_notifica_scadenza' => 30])
            ->assertSessionHasErrors('tipo_scadenza_default');

        $this->attivaAsd($this->associazione);

        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'tesseramento']))
            ->assertOk()
            ->assertSee('value="stagione"', false);
        $this->actingAs($this->admin)
            ->post(route('configurazioni.tesseramento'), ['tipo_scadenza_default' => 'stagione', 'giorni_notifica_scadenza' => 30])
            ->assertSessionHasNoErrors();
        $this->assertSame('stagione', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);

        $this->actingAs($this->admin)->post(route('configurazioni.asd'), [
            'attiva' => '1',
            'tipo_ente' => 'asd',
            'certificato_blocco_checkin' => 'nessuno',
            'certificato_eta_esenzione' => '6',
            'mese_inizio_stagione' => '7',
        ])->assertSessionHasNoErrors();
        $this->assertSame(7, $this->associazione->fresh()->asd()->mese_inizio_stagione);
    }

    public function test_passaggio_a_meta_anno_avviso_e_prolungamento(): void
    {
        $socio = $this->socio();
        $altro = $this->socio();
        $terzo = $this->socio();
        $quarto = $this->socio();
        // Tessere 2026 emesse ad anno solare, prima del cambio
        $solare = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);
        $annullata = Tessera::factory()->create(['socio_id' => $altro->id, 'numero_tessera' => '20269001', 'stato' => Tessera::STATO_ANNULLATA]);
        $annuale = Tessera::factory()->annuale()->create(['socio_id' => $terzo->id, 'numero_tessera' => '20269002']);
        $vecchia = Tessera::factory()->create(['socio_id' => $quarto->id, 'numero_tessera' => '20259001', 'anno_validita' => 2025, 'data_scadenza' => '2025-12-31']);
        $this->assertSame('2026-12-31', $solare->data_scadenza->toDateString());

        // Ad anno solare nessun avviso
        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'tesseramento']))
            ->assertOk()->assertDontSee('data-avviso-stagione', false);

        $this->aStagione();

        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'tesseramento']))
            ->assertOk()
            ->assertSee('data-avviso-stagione', false)
            ->assertSee('Una tessera scade')
            ->assertSee('stagione 2026/27');
        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'asd']))
            ->assertOk()
            ->assertSee('data-avviso-stagione', false)
            ->assertSee('id="affiliazioni"', false);

        // Un operatore non può prolungare
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole('operatore');
        $this->actingAs($operatore)->post(route('configurazioni.asd.prolunga-tessere'))->assertForbidden();
        $this->assertSame('2026-12-31', $solare->fresh()->data_scadenza->toDateString());

        $this->actingAs($this->admin)->post(route('configurazioni.asd.prolunga-tessere'))
            ->assertSessionHas('success', 'Una tessera portata a fine stagione.');

        $this->assertSame('2027-08-31', $solare->fresh()->data_scadenza->toDateString());
        $this->assertSame(Tessera::TIPO_SCADENZA_STAGIONE, $solare->fresh()->tipo_scadenza);
        $this->assertSame($annullata->data_scadenza->toDateString(), $annullata->fresh()->data_scadenza->toDateString());
        $this->assertSame($annuale->data_scadenza->toDateString(), $annuale->fresh()->data_scadenza->toDateString());
        $this->assertSame('2025-12-31', $vecchia->fresh()->data_scadenza->toDateString());

        // Nulla più da prolungare: l'avviso sparisce
        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'tesseramento']))
            ->assertOk()->assertDontSee('data-avviso-stagione', false);
    }

    public function test_cambio_del_mese_di_inizio_propone_il_prolungamento(): void
    {
        $this->aStagione(9);
        $socio = $this->socio();
        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);
        $this->assertSame('2027-08-31', $tessera->data_scadenza->toDateString());

        // Stagione da ottobre: la 2026/27 finisce il 30/09/2027
        $this->associazione->asd()->aggiorna(['mese_inizio_stagione' => 10]);
        $this->actingAs($this->admin)->post(route('configurazioni.asd.prolunga-tessere'))
            ->assertSessionHas('success', 'Una tessera portata a fine stagione.');

        $this->assertSame('2027-09-30', $tessera->fresh()->data_scadenza->toDateString());
    }

    /**
     * Pullfrog su #84: il prolungamento delle tessere è una pagina della
     * modalità ASD, dietro il middleware 'asd': spenta risponde 404 e non
     * tocca le tessere.
     */
    public function test_a_modalita_spenta_il_prolungamento_risponde_404(): void
    {
        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($this->socio());

        $this->actingAs($this->admin)->post(route('configurazioni.asd.prolunga-tessere'))->assertNotFound();

        $this->assertSame('2026-12-31', $tessera->fresh()->data_scadenza->toDateString());
    }
}
