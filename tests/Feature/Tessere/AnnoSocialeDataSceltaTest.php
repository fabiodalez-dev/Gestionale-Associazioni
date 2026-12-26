<?php

namespace Tests\Feature\Tessere;

use App\Exports\AnagraficaPro\QuoteAnnoSheet;
use App\Exports\StoricoTesseramentoExport;
use App\Models\Associazione;
use App\Models\Quota;
use App\Models\RiduzioneQuota;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Economia\SollecitoQuotaNotification;
use App\Services\Economia\EstrattoContoService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Quote\CalcoloQuota;
use App\Services\Rinnovi\RinnovoService;
use App\Services\Rinnovi\StoricoTesseramentoService;
use App\Services\Soci\TesseraAutomaticaService;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\TesseraQrService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #220 — anno sociale con giorno e mese di inizio scelti
 * dall'associazione, anche senza modalità ASD/SSD: tessere, quote,
 * assemblee e riduzioni seguono la data, l'anno si scrive "2026/2027" e il
 * cambio ad anno iniziato si conferma dopo aver visto che cosa comporta.
 */
class AnnoSocialeDataSceltaTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-10-20 09:00:00');

        $this->associazione = Associazione::factory()->create(['nome' => 'Circolo Prova', 'costo_tessera' => 30]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    private function dal(int $giorno, int $mese): void
    {
        $this->associazione->tesseramento()->aggiorna([
            'tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE,
            'anno_sociale_giorno' => $giorno,
            'anno_sociale_mese' => $mese,
        ]);
    }

    /** @param array<string, mixed> $dati */
    private function socio(array $dati = []): Socio
    {
        return Socio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Anna', 'cognome' => 'Rossi', 'stato' => Socio::STATO_ATTIVO]);
    }

    /** @param array<string, mixed> $dati */
    private function tessera(array $dati = []): Tessera
    {
        return Tessera::factory()->create($dati + [
            'associazione_id' => $this->associazione->id,
            'socio_id' => $dati['socio_id'] ?? $this->socio()->id,
            'anno_validita' => 2026,
            'data_emissione' => '2026-10-18',
            'data_scadenza' => '2026-12-31',
            'tipo_scadenza' => Tessera::TIPO_SCADENZA_SOLARE,
            'stato' => Tessera::STATO_ATTIVA,
        ]);
    }

    /** @param array<string, mixed> $dati */
    private function quota(Socio $socio, array $dati = []): Quota
    {
        return Quota::factory()->create($dati + [
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026, 'importo' => 30,
            'tipo' => 'Quota Associativa', 'data_scadenza' => '2026-12-31', 'data_pagamento' => null,
        ]);
    }

    /** @param array<string, mixed> $dati */
    private function salva(array $dati, ?Utente $utente = null): TestResponse
    {
        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.tesseramento'), $dati + [
                'tipo_scadenza_default' => 'sociale', 'giorni_notifica_scadenza' => 30, 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10,
            ]);
    }

    private function annoSociale(): AnnoSociale
    {
        return AnnoSociale::per($this->associazione->fresh());
    }

    public function test_il_quattordici_ottobre_e_l_anno_prima_il_quindici_quello_nuovo(): void
    {
        $this->dal(15, 10);

        $this->travelTo('2026-10-14 10:00:00');
        $prima = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($this->socio());
        $this->travelTo('2026-10-15 10:00:00');
        $dopo = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($this->socio());

        $this->assertSame([2025, '2026-10-14', 'sociale', '2025/2026'], [$prima?->anno_validita, $prima?->data_scadenza->toDateString(), $prima?->tipo_scadenza, $prima?->annoScritto()]);
        $this->assertSame([2026, '2027-10-14', 'sociale', '2026/2027'], [$dopo?->anno_validita, $dopo?->data_scadenza->toDateString(), $dopo?->tipo_scadenza, $dopo?->annoScritto()]);

        // L'anno comincia a mezzanotte in Italia, non a mezzanotte UTC
        $this->travelTo('2026-10-14 21:59:00');
        $this->assertSame(2025, $this->annoSociale()->corrente());
        $this->travelTo('2026-10-14 22:01:00');
        $this->assertSame(2026, $this->annoSociale()->corrente());
    }

    public function test_un_inizio_a_gennaio_diverso_dal_primo(): void
    {
        $this->dal(10, 1);
        $anno = $this->annoSociale();

        $this->travelTo('2027-01-09 10:00:00');
        $this->assertSame(2026, $anno->corrente());
        $this->travelTo('2027-01-10 10:00:00');
        $this->assertSame(2027, $anno->corrente());
        $this->assertSame(['2027/2028', 'dal 10/01/2027 al 09/01/2028', "l'anno sociale 2027/2028"], [$anno->etichetta(2027), $anno->periodo(2027), $anno->conArticolo(2027)]);
    }

    public function test_dal_primo_gennaio_e_la_stagione_senza_asd_sono_l_anno_solare(): void
    {
        $this->dal(1, 1);
        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($this->socio());
        $this->assertSame([2026, '2026-12-31', 'solare', '2026'], [$tessera?->anno_validita, $tessera?->data_scadenza->toDateString(), $tessera?->tipo_scadenza, $tessera?->annoScritto()]);
        $this->assertSame([false, 'anno', '2026'], [$this->annoSociale()->stagionale(), $this->annoSociale()->nome(), $this->annoSociale()->etichetta(2026)]);

        // Stagione salvata e modalità ASD spenta, anche con una data sociale rimasta nelle impostazioni
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => 'stagione', 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10]);
        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($this->socio());
        $this->assertSame([2026, '2026-12-31', 'solare', '2026'], [$tessera?->anno_validita, $tessera?->data_scadenza->toDateString(), $tessera?->tipo_scadenza, $tessera?->annoScritto()]);
    }

    public function test_con_la_modalita_asd_accesa_vale_la_data_scelta_e_la_stagione_resta_scritta_come_prima(): void
    {
        $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => 9]);
        $this->dal(15, 10);
        $this->assertSame(['2026/2027', 'anno sociale', '2027-10-14'], [$this->annoSociale()->etichetta(2026), $this->annoSociale()->nome(), $this->annoSociale()->fine(2026)->toDateString()]);

        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => 'stagione']);
        $this->assertSame(['2026/27', '2026', 'stagione'], [$this->annoSociale()->etichetta(2026), $this->annoSociale()->scritto(2026), $this->annoSociale()->nome()]);
    }

    public function test_il_rinnovo_e_l_apertura_dell_anno_seguono_la_data(): void
    {
        $this->dal(15, 10);
        $socio = $this->socio();
        $this->travelTo('2027-02-10 09:00:00');

        $this->assertSame(2026, app(RinnovoService::class)->annoRinnovo($socio));
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('apertura-anno.index', ['anno' => 2027]))->assertOk()->assertSee("Apri l'anno sociale 2027/2028")->assertDontSee('stagione');
        $this->post(route('apertura-anno.genera'), ['anno' => 2027])->assertSessionHas('success', fn (string $testo): bool => str_starts_with($testo, 'Anno sociale 2027/2028 aperto: generate 1'));
        $this->assertSame(1, Quota::withoutGlobalScopes()->where('socio_id', $socio->id)->where('anno', 2027)->count());
    }

    public function test_la_riduzione_da_marzo_parte_dal_primo_marzo(): void
    {
        $this->dal(15, 10);
        RiduzioneQuota::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Anno iniziato', 'tipo' => 'ingresso', 'parametri' => ['dal_mese' => 3], 'percentuale' => 50]);
        $importo = fn (string $ingresso): float => (float) app(CalcoloQuota::class)->attributi($this->socio(['data_iscrizione' => $ingresso]), 40, 2026)['importo'];

        $this->assertSame([40.0, 40.0, 20.0, 20.0, 40.0], array_map($importo, ['2026-10-15', '2027-02-28', '2027-03-01', '2027-10-14', '2027-10-15']));
    }

    public function test_dopo_il_primo_gennaio_ha_diritto_di_voto_chi_ha_pagato_l_anno_sociale(): void
    {
        $this->dal(15, 10);
        $inRegola = $this->socio();
        $this->quota($inRegola, ['data_pagamento' => '2026-11-02']);
        $annoPrima = $this->socio();
        $this->quota($annoPrima, ['anno' => 2025, 'data_pagamento' => '2026-01-10']);
        $riunione = Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id, 'data_ora' => '2027-01-20 18:00:00', 'requisito_quota_pagata' => true]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('riunioni.aventi-diritto', $riunione))->assertSessionHas('success');

        $this->assertSame([$inRegola->id], RiunionePartecipante::query()->where('riunione_id', $riunione->id)->pluck('socio_id')->all());
    }

    public function test_la_ricevuta_ha_il_numero_dell_anno_del_pagamento(): void
    {
        $this->dal(15, 10);
        $this->travelTo('2027-03-15 09:00:00');
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($this->quota($this->socio(), ['data_pagamento' => '2027-03-10', 'metodo_pagamento' => 'contanti']))?->refresh();

        $this->assertSame([1, 2027, '2026/2027'], [$ricevuta?->numero, $ricevuta?->anno, $ricevuta?->anno_riferimento]);
    }

    public function test_l_anno_e_per_esteso_su_tessera_verifica_stampa_ed_elenchi(): void
    {
        $this->dal(15, 10);
        $socio = $this->socio();
        $tessera = app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);
        $this->assertNotNull($tessera);
        $quota = $this->quota($socio);
        $firma = app(TesseraQrService::class)->signature($tessera);

        $this->get(app(TesseraQrService::class)->verificationUrl($tessera))->assertOk()->assertSee('2026/2027');
        // Il campo di prima resta un numero, quello nuovo è la forma da mostrare
        $this->getJson(route('tessere.verifica.json', ['tessera' => $tessera->id, 'signature' => $firma]))->assertOk()
            ->assertJsonPath('tessera.anno_validita', 2026)->assertJsonPath('tessera.anno_scritto', '2026/2027');

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('tessere.stampa', $tessera))->assertOk()->assertSee('2026/2027');
        $this->get(route('tessere.index'))->assertOk()->assertSee('Tessere 2026/2027')->assertSee('Anno sociale')->assertDontSee('Stagione sportiva');
        $this->get(route('quote.index'))->assertOk()->assertSee('Quota Associativa 2026/2027');
        $this->get(route('soci.show', ['socio' => $socio, 'tab' => 'quote-tessere']))->assertOk()->assertSee('2026/2027');
        $pdf = null;
        View::composer('tessere.pdf', function ($vista) use (&$pdf): void {
            $pdf ??= $vista->getData();
        });
        $this->get(route('tessere.pdf', $tessera))->assertOk();
        $this->assertIsArray($pdf);
        $this->assertStringContainsString('Tessera Associativa - 2026/2027', view('tessere.pdf', $pdf)->render());
        $this->assertStringContainsString('2026/2027', $quota->getDescrizioneRiga());

        $csv = $this->get(route('tessere.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026/2027', $csv);
    }

    public function test_l_anno_e_per_esteso_nell_area_soci(): void
    {
        $this->dal(15, 10);
        $socio = $this->socio(['email' => 'anna.rossi@example.com', 'password_hash' => 'password']);
        app(TesseraAutomaticaService::class)->creaPerAnnoCorrente($socio);
        $this->quota($socio);

        $this->actingAs($socio, 'socio');
        $this->get(route('area-soci.dashboard'))->assertOk()->assertSee('Tessera socio 2026/2027');
        $this->get(route('area-soci.tessere'))->assertOk()->assertSee('2026/2027')->assertSee('Anno sociale');
        $this->get(route('area-soci.quote'))->assertOk()->assertSee('2026/2027');
    }

    public function test_l_anno_e_per_esteso_in_email_estratto_conto_ed_excel(): void
    {
        $this->dal(15, 10);
        $socio = $this->socio(['email' => 'anna.rossi@example.com']);
        $quota = $this->quota($socio);

        $email = (new SollecitoQuotaNotification($quota))->toMail($socio);
        $this->assertStringStartsWith('Promemoria: quota 2026/2027 da pagare', $email->subject);
        $this->assertStringContainsString('Quota 2026/2027', app(EstrattoContoService::class)->righe($socio)->pluck('descrizione')->implode(', '));
        // Excel non accetta la barra nel nome del foglio
        $foglio = new QuoteAnnoSheet($this->associazione->fresh(), 2026);
        $this->assertSame('Quote 2026-2027', $foglio->title());
        $this->assertContains('2026/2027', $foglio->map($quota->fresh()));
        $this->assertSame('2026/2027', (new StoricoTesseramentoExport($socio, app(StoricoTesseramentoService::class)))->collection()->first()[0]);
    }

    public function test_un_giorno_che_non_esiste_si_rifiuta(): void
    {
        $this->salva(['anno_sociale_giorno' => 29, 'anno_sociale_mese' => 2])->assertSessionHasErrors(['anno_sociale_giorno' => "Il 29 febbraio non si può scegliere: c'è solo negli anni bisestili."]);
        $this->salva(['anno_sociale_giorno' => 31, 'anno_sociale_mese' => 4])->assertSessionHasErrors(['anno_sociale_giorno' => 'Questo giorno non esiste nel mese scelto.']);
        $this->salva(['anno_sociale_giorno' => 0])->assertSessionHasErrors('anno_sociale_giorno');
        $this->salva(['anno_sociale_mese' => 13])->assertSessionHasErrors('anno_sociale_mese');
        $this->salva(['anno_sociale_giorno' => ''])->assertSessionHasErrors('anno_sociale_giorno');
        $this->assertSame('solare', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);

        // Con un altro tipo la data non conta e resta quella salvata
        $this->salva(['tipo_scadenza_default' => 'annuale', 'anno_sociale_giorno' => 31, 'anno_sociale_mese' => 2])->assertSessionHasNoErrors();
        $this->assertSame(['annuale', 1, 1], [$this->associazione->fresh()->tesseramento()->tipo_scadenza_default, $this->associazione->fresh()->tesseramento()->anno_sociale_giorno, $this->associazione->fresh()->tesseramento()->anno_sociale_mese]);
    }

    public function test_senza_quote_ne_tessere_si_salva_subito_e_solo_per_la_propria_associazione(): void
    {
        $altra = Associazione::factory()->create(['nome' => 'Altra associazione']);
        $this->tessera(['associazione_id' => $altra->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $altra->id])->id]);

        $this->salva([])->assertSessionMissing('cambio_anno')
            ->assertSessionHas('success', "Impostazioni tesseramento aggiornate. È in corso l'anno sociale 2026/2027, dal 15/10/2026 al 14/10/2027.");

        $this->assertSame(['sociale', 15, 10], [$this->associazione->fresh()->tesseramento()->tipo_scadenza_default, $this->associazione->fresh()->tesseramento()->anno_sociale_giorno, $this->associazione->fresh()->tesseramento()->anno_sociale_mese]);
        $this->assertFalse(AnnoSociale::per($altra->fresh())->stagionale());
        $this->assertSame('2026', Tessera::withoutGlobalScopes()->where('associazione_id', $altra->id)->sole()->annoScritto());
    }

    public function test_ad_anno_iniziato_si_salva_solo_dopo_aver_visto_che_cosa_cambia(): void
    {
        $socio = $this->socio();
        $this->quota($socio);
        $this->tessera(['socio_id' => $socio->id, 'data_emissione' => '2026-02-10']);
        $this->tessera();

        $risposta = $this->salva([])->assertSessionHas('cambio_anno');
        $this->assertSame('solare', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);
        $this->followRedirects($risposta)->assertOk()->assertSee('Non è ancora salvato')->assertSee('name="conferma_inizio" value="15/10"', false)
            ->assertSee('Anno sociale 2026/2027')->assertSee('dal 15/10/2026 al 14/10/2027')->assertSee('una quota')->assertSee('2 tessere')
            ->assertSee('Una tessera è stata emessa')->assertSee('prima del 15/10/2026');

        // La conferma vale solo per la data mostrata
        $this->salva(['conferma_inizio' => '15/10', 'anno_sociale_giorno' => 1, 'anno_sociale_mese' => 9])->assertSessionHas('cambio_anno');
        $this->assertSame('solare', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);

        $prima = Tessera::withoutGlobalScopes()->orderBy('id')->get()->toArray();
        $this->followRedirects($this->salva(['conferma_inizio' => '15/10']))->assertOk()
            ->assertSee('data-anni-sociali', false)->assertSee('Una tessera è stata emessa')->assertSee('Prolunga le tessere a fine anno sociale');
        $this->assertSame('sociale', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);
        // Nessuna tessera si riscrive da sola
        $this->assertSame($prima, Tessera::withoutGlobalScopes()->orderBy('id')->get()->toArray());
    }

    public function test_a_febbraio_l_avviso_dice_che_l_anno_cambia_numero(): void
    {
        $this->travelTo('2027-02-10 09:00:00');
        $this->tessera(['anno_validita' => 2027, 'data_emissione' => '2027-01-15', 'data_scadenza' => '2027-12-31']);

        $this->followRedirects($this->salva([]))->assertOk()->assertSee("l'anno in corso cambia numero", false)->assertSee('dal 15/10/2027 al 14/10/2028');
    }

    public function test_il_prolungamento_senza_asd_lascia_fuori_le_tessere_emesse_prima(): void
    {
        $dopo = $this->tessera();
        $prima = $this->tessera(['data_emissione' => '2026-02-10']);
        $annullata = $this->tessera(['stato' => Tessera::STATO_ANNULLATA]);
        $altra = Associazione::factory()->create(['nome' => 'Altra associazione']);
        $altrui = $this->tessera(['associazione_id' => $altra->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $altra->id])->id]);
        $scadenza = fn (Tessera $tessera): string => Tessera::withoutGlobalScopes()->findOrFail($tessera->id)->data_scadenza->toDateString();
        $prolunga = fn (?Utente $utente = null): TestResponse => $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id])->post(route('configurazioni.asd.prolunga-tessere'));

        // Anno solare e niente ASD: la pagina non c'è
        $prolunga()->assertNotFound();
        $this->dal(15, 10);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole('operatore');
        $prolunga($operatore)->assertForbidden();
        $this->assertSame('2026-12-31', $scadenza($dopo));

        $prolunga()->assertSessionHas('success', 'Una tessera portata a fine anno sociale.');
        $this->assertSame(['2027-10-14', '2026-12-31', '2026-12-31', '2026-12-31'], array_map($scadenza, [$dopo, $prima, $annullata, $altrui]));
        $this->assertSame('sociale', $dopo->fresh()?->tipo_scadenza);
        $prolunga()->assertSessionHas('success', 'Nessuna tessera da prolungare.');
    }

    public function test_chi_non_gestisce_le_configurazioni_non_cambia_l_anno(): void
    {
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole('operatore');

        $this->salva([], $operatore)->assertForbidden();
        $this->assertSame('solare', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);
    }

    public function test_il_form_della_piattaforma_non_perde_l_anno_sociale(): void
    {
        $this->dal(15, 10);
        $super = Utente::factory()->superAdmin()->create();
        $super->assignRole('super_admin');

        $this->actingAs($super)->put(route('associazioni.update', $this->associazione), [
            'nome' => 'Circolo Nuovo', 'email' => $this->associazione->email, 'tipo_scadenza_default' => 'solare', 'giorni_notifica_scadenza' => 30, 'attiva' => '1',
        ])->assertSessionHasNoErrors();

        $scelte = $this->associazione->fresh()->tesseramento();
        $this->assertSame(['Circolo Nuovo', 'sociale', 15, 10], [$this->associazione->fresh()->nome, $scelte->tipo_scadenza_default, $scelte->anno_sociale_giorno, $scelte->anno_sociale_mese]);
    }
}
