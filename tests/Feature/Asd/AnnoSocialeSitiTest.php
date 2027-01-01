<?php

namespace Tests\Feature\Asd;

use App\Exports\AnagraficaPro\AnagraficaProExport;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\EmailQueue;
use App\Models\EmailTemplate;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Models\Utente;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Rinnovi\RinnovoService;
use App\Services\Soci\TesseraAutomaticaService;
use App\Services\Tessere\TesseraIssuer;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 2 — ogni punto che prima usava now()->year o il 31/12
 * ora passa da AnnoSociale. Ogni test gira su tre scenari:
 * - associazione a stagione (dal 1° settembre): 1/10/2026 e 15/3/2027 sono
 *   la stagione 2026/27, 1/9/2027 la 2027/28;
 * - associazione ad anno solare (modalità ASD accesa o mai toccata):
 *   l'anno della data, come prima;
 * - stagione salvata ma modalità ASD spenta: anno solare, come prima.
 */
class AnnoSocialeSitiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private bool $stagionale = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create(['nome' => 'Polisportiva Test', 'costo_tessera' => 30]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function scenari(): array
    {
        return [
            'stagione 1 ottobre 2026' => ['stagione', '2026-10-01', 2026],
            'stagione 15 marzo 2027' => ['stagione', '2027-03-15', 2026],
            'stagione 1 settembre 2027' => ['stagione', '2027-09-01', 2027],
            'solare con ASD 1 ottobre 2026' => ['solare', '2026-10-01', 2026],
            'solare con ASD 15 marzo 2027' => ['solare', '2027-03-15', 2027],
            'solare con ASD 1 settembre 2027' => ['solare', '2027-09-01', 2027],
            'senza ASD 15 marzo 2027' => ['nessuna', '2027-03-15', 2027],
            'stagione con ASD spenta 15 marzo 2027' => ['spenta', '2027-03-15', 2027],
            'stagione con ASD spenta 1 ottobre 2026' => ['spenta', '2026-10-01', 2026],
        ];
    }

    private function prepara(string $modo, string $data): void
    {
        if ($modo !== 'nessuna') {
            $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => 9]);
            $this->associazione->tesseramento()->aggiorna([
                'tipo_scadenza_default' => $modo === 'solare' ? Tessera::TIPO_SCADENZA_SOLARE : Tessera::TIPO_SCADENZA_STAGIONE,
            ]);
        }
        if ($modo === 'spenta') {
            $this->associazione->asd()->aggiorna(['attiva' => false]);
        }

        $this->stagionale = $modo === 'stagione';
        $this->associazione = $this->associazione->fresh();
        Carbon::setTestNow($data.' 10:00:00');
    }

    private function fine(int $anno): string
    {
        return $this->stagionale ? ($anno + 1).'-08-31' : $anno.'-12-31';
    }

    private function etichetta(int $anno): string
    {
        return $this->stagionale ? $anno.'/'.substr((string) ($anno + 1), -2) : (string) $anno;
    }

    private function tipo(): string
    {
        return $this->stagionale ? Tessera::TIPO_SCADENZA_STAGIONE : Tessera::TIPO_SCADENZA_SOLARE;
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id] + $attributi);
    }

    // ── Tessere ─────────────────────────────────────────────────────────

    #[DataProvider('scenari')]
    public function test_tessera_issuer_emetti(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $tessera = app(TesseraIssuer::class)->emetti($this->socio());

        $this->assertSame($anno, $tessera->anno_validita);
        $this->assertSame($this->fine($anno), $tessera->data_scadenza->toDateString());
        $this->assertSame($this->tipo(), $tessera->tipo_scadenza);
        $this->assertStringStartsWith((string) $anno, $tessera->numero_tessera);
    }

    #[DataProvider('scenari')]
    public function test_tessera_issuer_emetti_se_assente(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $tessera = app(TesseraIssuer::class)->emettiSeAssente($this->socio());

        $this->assertSame($anno, $tessera->anno_validita);
        $this->assertSame($this->fine($anno), $tessera->data_scadenza->toDateString());
    }

    #[DataProvider('scenari')]
    public function test_email_di_rinnovo_con_l_anno_della_tessera(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        SmtpSetting::create(['associazione_id' => $this->associazione->id, 'smtp_host' => 'smtp.test', 'smtp_pass_encrypted' => 'x', 'auto_rinnovo_tessera' => true]);
        EmailTemplate::create([
            'associazione_id' => $this->associazione->id,
            'codice' => 'rinnovo_tessera',
            'nome' => 'Rinnovo',
            'oggetto' => 'Tessera {ANNO_VALIDITA}',
            'corpo_html' => '<p>Valida per {ANNO_VALIDITA}.</p>',
            'attivo' => true,
        ]);
        $socio = $this->socio();

        app(TesseraIssuer::class)->emetti($socio, [], accodaEmail: true);

        $email = EmailQueue::allTenants()->where('socio_id', $socio->id)->sole();
        $this->assertStringContainsString('Valida per '.$this->etichetta($anno).'.', $email->body_html);
    }

    #[DataProvider('scenari')]
    public function test_pdf_della_tessera_con_l_anno_della_tessera(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        TesseraTemplate::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Base', 'contenuto' => 'Socio per {ANNO_VALIDITA}', 'attivo' => true]);
        $socio = $this->socio();
        $tessera = app(TesseraIssuer::class)->emetti($socio);

        $testo = app(TesseraPdfRenderer::class)->testoTessera($tessera, $socio, $this->associazione, '', '');

        $this->assertStringContainsString('Socio per '.$this->etichetta($anno), $testo);
    }

    #[DataProvider('scenari')]
    public function test_tessera_automatica(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($this->socio());

        $this->assertSame($anno, $tessera?->anno_validita);
        $this->assertSame($this->fine($anno), $tessera->data_scadenza->toDateString());
    }

    #[DataProvider('scenari')]
    public function test_tessere_elenco_e_modale_di_emissione(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $this->actingAs($this->admin)->get(route('tessere.index'))
            ->assertOk()
            ->assertViewHas('anno', $anno)
            ->assertViewHas('annoCorrente', $anno)
            ->assertViewHas('numeroSuggerito', $anno.'0001')
            ->assertViewHas('scadenzaSuggerita', $this->fine($anno))
            ->assertSee('Genera Tessere '.$this->etichetta($anno));
    }

    #[DataProvider('scenari')]
    public function test_tessere_export_dell_anno_sociale(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $risposta = $this->actingAs($this->admin)->get(route('tessere.export'));

        $risposta->assertOk();
        $this->assertStringContainsString('tessere-'.$anno.'-', (string) $risposta->headers->get('content-disposition'));
    }

    #[DataProvider('scenari')]
    public function test_modifica_tessera_ricalcola_la_scadenza(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $socio = $this->socio();
        $tessera = app(TesseraIssuer::class)->emetti($socio, ['data_scadenza' => '2030-01-01']);

        $this->actingAs($this->admin)->put(route('tessere.update', $tessera), [
            'socio_id' => $socio->id,
            'numero_tessera' => $tessera->numero_tessera,
            'anno_validita' => $anno,
            'data_emissione' => OraItaliana::oggi()->toDateString(),
            'data_scadenza' => '',
            'stato' => Tessera::STATO_ATTIVA,
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->fine($anno), $tessera->fresh()->data_scadenza->toDateString());
        $this->assertSame($this->tipo(), $tessera->fresh()->tipo_scadenza);
    }

    #[DataProvider('scenari')]
    public function test_stampa_massiva_senza_anno_usa_l_anno_sociale(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        Tessera::factory()->create(['socio_id' => $this->socio()->id, 'anno_validita' => $anno, 'numero_tessera' => $anno.'0001']);

        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva'))
            ->assertSessionMissing('warning');

        // Solo tessere di un altro anno: nessuna da stampare
        Tessera::query()->update(['anno_validita' => $anno + 1, 'anno_non_annullata' => $anno + 1]);
        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva'))
            ->assertSessionHas('warning', 'Nessuna tessera da stampare con i filtri selezionati.');
    }

    // ── Quote, pagamenti, rinnovi ───────────────────────────────────────

    #[DataProvider('scenari')]
    public function test_quota_creata_per_il_socio(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $quota = PaymentService::createQuotaForSocio($this->socio(), 10.0);

        $this->assertSame($anno, $quota->anno);
        $this->assertSame($this->fine($anno), $quota->data_scadenza->toDateString());
    }

    #[DataProvider('scenari')]
    public function test_tessera_dopo_pagamento(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $tessera = app(PaymentService::class)->createTesseraForSocio($this->socio());

        $this->assertSame($anno, $tessera?->anno_validita);
    }

    #[DataProvider('scenari')]
    public function test_attivazione_automatica_al_pagamento_online(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        Notification::fake();
        PaymentGatewaySetting::factory()->conStripe()->create(['associazione_id' => $this->associazione->id, 'auto_attivazione_pagamento' => true]);
        $socio = $this->socio(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => $anno]);

        app(PaymentService::class)->onPaymentCompleted($quota->id, $this->associazione->id, 'stripe', 'tx_stagione');

        $this->assertSame(Socio::STATO_ATTIVO, $socio->fresh()->stato);
        $tessera = Tessera::allTenants()->where('socio_id', $socio->id)->sole();
        $this->assertSame($anno, $tessera->anno_validita);
        $this->assertSame($this->fine($anno), $tessera->data_scadenza->toDateString());
    }

    #[DataProvider('scenari')]
    public function test_rinnovo_self_service(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $socio = $this->socio(['password_hash' => 'password']);
        $rinnovi = app(RinnovoService::class);

        $this->assertSame($anno, $rinnovi->annoCorrente($socio));
        $this->assertSame($anno, $rinnovi->annoRinnovo($socio));
        $this->assertSame($anno, $rinnovi->quotaPerRinnovo($socio)?->anno);

        $this->actingAs($socio, 'socio')->get(route('area-soci.dashboard'))
            ->assertOk()
            ->assertSee('Rinnova per il '.$this->etichetta($anno));

        // Stesso pulsante nell'area account del mini-sito pubblico
        $this->associazione->forceFill(['frontend_pubblico_attivo' => true])->save();
        $account = Account::factory()->collegatoASocio($socio)->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($account, 'account')->get(route('pubblico.account.tessera', $this->associazione))
            ->assertOk()
            ->assertSee('Rinnova per il '.$this->etichetta($anno));
    }

    #[DataProvider('scenari')]
    public function test_conferma_pagamento_della_preiscrizione(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $socio = $this->socio(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);

        $this->actingAs($this->admin)
            ->post(route('soci.conferma-pagamento', $socio), ['importo' => '30', 'metodo' => 'contanti'])
            ->assertSessionHasNoErrors();

        $quota = Quota::query()->where('socio_id', $socio->id)->sole();
        $this->assertSame($anno, $quota->anno);
        $this->assertSame($this->fine($anno), $quota->data_scadenza->toDateString());
        $this->assertSame($anno, Tessera::query()->where('socio_id', $socio->id)->sole()->anno_validita);
    }

    #[DataProvider('scenari')]
    public function test_quota_di_ammissione_dell_anno_sociale(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $crea = new ReflectionMethod(ApprovazioneIscrizioneService::class, 'creaQuotaAmmissione');
        $servizio = app(ApprovazioneIscrizioneService::class);

        // Quota dell'anno sociale già presente: nessuna nuova quota
        $conQuota = $this->socio();
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $conQuota->id, 'anno' => $anno]);
        $this->assertNull($crea->invoke($servizio, $conQuota));

        // Solo la quota dell'anno prima: si crea quella dell'anno sociale
        $senzaQuota = $this->socio();
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $senzaQuota->id, 'anno' => $anno - 1]);
        $quota = $crea->invoke($servizio, $senzaQuota);
        $this->assertInstanceOf(Quota::class, $quota);
        $this->assertSame($anno, $quota->anno);
    }

    #[DataProvider('scenari')]
    public function test_apertura_anno_dalla_pagina(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $socio = $this->socio();

        $this->actingAs($this->admin)->get(route('apertura-anno.index'))
            ->assertOk()
            ->assertViewHas('annoCorrente', $anno)
            ->assertViewHas('anno', $anno + 1)
            ->assertSee('Quote '.$this->etichetta($anno + 1).' già presenti');

        $this->actingAs($this->admin)->post(route('apertura-anno.genera'), ['anno' => $anno + 1])->assertSessionHasNoErrors();

        $quota = Quota::query()->where('socio_id', $socio->id)->sole();
        $this->assertSame($anno + 1, $quota->anno);
        $this->assertSame($this->fine($anno + 1), $quota->data_scadenza->toDateString());
    }

    #[DataProvider('scenari')]
    public function test_apertura_anno_da_riga_di_comando(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $socio = $this->socio();

        $this->artisan('rinnovi:apri-anno', ['--associazione' => $this->associazione->id])->assertSuccessful();

        $quota = Quota::allTenants()->where('socio_id', $socio->id)->sole();
        $this->assertSame($anno + 1, $quota->anno);
        $this->assertSame($this->fine($anno + 1), $quota->data_scadenza->toDateString());
    }

    #[DataProvider('scenari')]
    public function test_campagna_rinnovi(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $socio = $this->socio();

        $this->actingAs($this->admin)->get(route('campagna-rinnovi.index'))
            ->assertOk()
            ->assertViewHas('anno', $anno)
            ->assertSee('Campagna rinnovi '.$this->etichetta($anno));

        $this->actingAs($this->admin)->post(route('campagna-rinnovi.invia'), ['socio_ids' => [$socio->id]])
            ->assertSessionHas('success', fn (string $messaggio) => str_starts_with($messaggio, 'Campagna rinnovi '.$this->etichetta($anno).':'));
    }

    // ── Elenchi, KPI ed export ──────────────────────────────────────────

    #[DataProvider('scenari')]
    public function test_kpi_delle_quote(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio()->id, 'anno' => $anno, 'importo' => 30, 'data_pagamento' => OraItaliana::oggi()->toDateString()]);

        $risposta = $this->actingAs($this->admin)->get(route('quote.index'))->assertOk();

        $this->assertSame($anno, $risposta->viewData('kpi')['anno']);
        $this->assertSame(30.0, $risposta->viewData('kpi')['incassato']);
        $risposta->assertSee('Incassato '.$this->etichetta($anno));
    }

    #[DataProvider('scenari')]
    public function test_dashboard(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio()->id, 'anno' => $anno, 'importo' => 30, 'data_pagamento' => OraItaliana::oggi()->toDateString()]);

        $risposta = $this->actingAs($this->admin)->get('/dashboard')->assertOk();

        $this->assertSame(1, $risposta->viewData('stats')['quote_pagate']);
        $this->assertSame(30.0, $risposta->viewData('panoramica')['incassi']['incassato_anno']);
        $risposta->assertSee('Quote incassate '.$this->etichetta($anno));
    }

    #[DataProvider('scenari')]
    public function test_elenco_soci_quote_non_pagate(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $this->actingAs($this->admin)->get(route('soci.index'))
            ->assertOk()
            ->assertSee('Quote non pagate '.$this->etichetta($anno));
    }

    #[DataProvider('scenari')]
    public function test_nuovo_socio_e_richieste_di_iscrizione(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);

        $this->actingAs($this->admin)->get(route('soci.create'))
            ->assertOk()
            ->assertSee('Tessera '.$this->etichetta($anno));
        $this->actingAs($this->admin)->get(route('richieste-iscrizione.index'))
            ->assertOk()
            ->assertSee('Genera la quota associativa '.$this->etichetta($anno).' (da pagare)');
    }

    #[DataProvider('scenari')]
    public function test_storico_tesseramento_nella_scheda_socio(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        $socio = $this->socio();
        app(TesseraIssuer::class)->emetti($socio);

        $this->actingAs($this->admin)->get(route('soci.show', $socio))
            ->assertOk()
            ->assertSee('<td class="fw-semibold">'.$this->etichetta($anno).'</td>', false);
    }

    #[DataProvider('scenari')]
    public function test_export_anagrafica_dell_anno_sociale(string $modo, string $data, int $anno): void
    {
        $this->prepara($modo, $data);
        // Il nome del file contiene i secondi
        $this->freezeSecond();
        Excel::fake();

        $this->actingAs($this->admin)->get(route('export-import.index'))
            ->assertOk()
            ->assertViewHas('anno', $anno);

        $this->actingAs($this->admin)->get(route('export-import.export'));

        Excel::assertDownloaded(
            'anagrafica_'.Str::slug($this->associazione->nome).'_'.$anno.'_'.OraItaliana::adesso()->format('Ymd_His').'.xlsx',
            fn (AnagraficaProExport $export) => true,
        );
    }

    // ── Form associazione del super admin ──────────────────────────────

    public function test_form_associazione_mantiene_la_stagione_solo_in_modalita_asd(): void
    {
        $super = Utente::factory()->superAdmin()->create();
        $dati = ['nome' => $this->associazione->nome, 'email' => $this->associazione->email, 'tipo_scadenza_default' => 'stagione', 'giorni_notifica_scadenza' => 30, 'attiva' => 1];

        // Modalità spenta: niente opzione, e "stagione" torna all'anno solare
        $this->actingAs($super)->get(route('associazioni.index', ['edit' => $this->associazione->id]))
            ->assertOk()->assertDontSee('Stagione sportiva');
        $this->actingAs($super)->put(route('associazioni.update', $this->associazione), $dati)->assertSessionHasNoErrors();
        $this->assertSame('solare', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);

        // Modalità accesa: opzione presente e valore salvato
        $this->attivaAsd($this->associazione);
        $this->actingAs($super)->get(route('associazioni.index', ['edit' => $this->associazione->id]))
            ->assertOk()->assertSee('Stagione sportiva');
        $this->actingAs($super)->put(route('associazioni.update', $this->associazione), $dati)->assertSessionHasNoErrors();
        $this->assertSame('stagione', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);
    }
}
