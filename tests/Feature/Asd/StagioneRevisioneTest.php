<?php

namespace Tests\Feature\Asd;

use App\Models\AdesioneProposta;
use App\Models\AffiliazioneSportiva;
use App\Models\Associazione;
use App\Models\DelegaRiunione;
use App\Models\Elezione;
use App\Models\EmailQueue;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Proposta;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\SavedFilter;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\Asd\ProlungaTessereStagione;
use App\Services\Registro\LibroSociService;
use App\Services\Rinnovi\StoricoTesseramentoService;
use App\Services\Struttura\AssembleaService;
use App\Services\Struttura\ElezioniService;
use App\Services\Struttura\ProposteService;
use App\Services\Struttura\VotoAssembleaService;
use App\Services\Tessere\AnnoSociale;
use App\Settings\PartecipazioneSettings;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 2 — correzioni dalla revisione CodeRabbit di #88:
 * qualifica che vale solo con la modalità accesa, voto e adesioni di chi
 * passa a tesserato, anno sociale nella vista globale, testi della campagna
 * rinnovi, prolungamento delle tessere, tipo scadenza conservato a modalità
 * spenta, form ed export dei tesseramenti sportivi, storico per stagione.
 */
class StagioneRevisioneTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-10-15 10:00:00');

        $this->associazione = Associazione::factory()->create(['nome' => 'Polisportiva Revisione', 'costo_tessera' => 30]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => 9]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function aStagione(): void
    {
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_STAGIONE]);
        $this->associazione = $this->associazione->fresh();
    }

    private function spegniAsd(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->associazione = $this->associazione->fresh();
    }

    private function socio(string $qualifica = Socio::QUALIFICA_SOCIO, array $attributi = []): Socio
    {
        return Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'qualifica' => $qualifica,
            'data_iscrizione' => OraItaliana::giorno()->subYears(2)->toDateString(),
            'data_nascita' => OraItaliana::giorno()->subYears(30)->toDateString(),
        ], $attributi));
    }

    private function come(Utente $utente): self
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);

        return $this;
    }

    // ── Qualifica: vale solo con la modalità ASD accesa ─────────────────

    public function test_spenta_la_modalita_il_solo_tesserato_torna_socio_effettivo(): void
    {
        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO);
        $this->assertFalse($atleta->isSocioEffettivo());

        $this->spegniAsd();

        $atleta = $atleta->fresh();
        $this->assertSame(Socio::QUALIFICA_TESSERATO, $atleta->qualifica, 'La qualifica resta salvata.');
        $this->assertTrue($atleta->isSocioEffettivo());
        $this->assertContains($atleta->id, Socio::query()->withoutGlobalScopes()->sociEffettivi($this->associazione->id)->pluck('id')->all());

        // Libro soci (scope del tenant corrente)
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $ids = collect(app(LibroSociService::class)->righe())->map(fn (array $r) => $r['socio']->id)->all();
        $this->assertContains($atleta->id, $ids);

        // Aventi diritto dell'assemblea
        $riunione = Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id, 'data_ora' => now()->addWeek()]);
        app(AssembleaService::class)->generaAventiDiritto($riunione);
        $this->assertContains($atleta->id, $riunione->partecipanti()->pluck('socio_id')->all());

        // Elettorato, calcolato fuori dal pannello (nessun tenant in sessione)
        auth()->logout();
        session()->flush();
        $elezione = Elezione::create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id, 'data_ora' => now()->addWeek(), 'voto_online' => true])->id,
            'organo' => 'direttivo',
            'posti' => 2,
            'max_preferenze' => 2,
            'durata_mandato_mesi' => 36,
            'candidature_dal' => OraItaliana::giorno()->subDay()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addDays(3)->toDateString(),
            'regola_parita' => 'anzianita_iscrizione',
        ]);
        $this->assertContains($atleta->id, app(ElezioniService::class)->elettori($elezione)->pluck('id')->all());
    }

    public function test_spenta_la_modalita_il_filtro_qualifica_di_un_preset_non_si_applica(): void
    {
        // Cognomi fissi: quelli casuali possono comparire in indirizzi e città degli altri
        $socio = $this->socio(attributi: ['cognome' => 'Zuccherodoro']);
        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO, ['cognome' => 'Quercialta']);
        $preset = SavedFilter::query()->create([
            'associazione_id' => $this->associazione->id,
            'user_id' => $this->admin->id,
            'scope' => 'soci',
            'name' => 'Solo atleti',
            'params_json' => ['qualifica' => 'tesserato', 'tessera_stato' => 'all'],
        ]);

        $this->come($this->admin)->get(route('soci.index', ['preset_id' => $preset->id]))
            ->assertOk()->assertSee($atleta->cognome)->assertDontSee($socio->cognome);

        $this->spegniAsd();

        $this->come($this->admin)->get(route('soci.index', ['preset_id' => $preset->id]))
            ->assertOk()->assertSee($atleta->cognome)->assertSee($socio->cognome);
    }

    // ── Proposte: contano le adesioni dei soli soci effettivi ───────────

    public function test_l_adesione_di_chi_passa_a_tesserato_non_fa_scattare_la_soglia(): void
    {
        $this->associazione->impostazioni(PartecipazioneSettings::class)->aggiorna([
            'proposte_soglia' => 100,
            'proposte_soglia_percentuale' => true,
            'proposte_moderazione' => false,
        ]);
        $a = $this->socio();
        $b = $this->socio();
        $c = $this->socio();
        $this->socio();

        $service = app(ProposteService::class);
        $proposta = $service->presenta($a, ['titolo' => 'Nuova palestra', 'testo' => 'Testo', 'categoria' => 'altro', 'destinatario' => 'direttivo']);
        $proposta->forceFill(['stato' => Proposta::STATO_PUBBLICATA])->save();
        $service->aderisci($proposta->fresh(), $b);

        // B diventa solo tesserato: la soglia scende a 3 soci effettivi
        $b->forceFill(['qualifica' => Socio::QUALIFICA_TESSERATO])->save();
        $this->assertSame(3, $service->soglia($this->associazione->fresh()));

        $service->aderisci($proposta->fresh(), $c);

        // Tre adesioni, ma solo A e C sono soci effettivi
        $this->assertSame(3, AdesioneProposta::query()->withoutGlobalScopes()->where('proposta_id', $proposta->id)->count());
        $this->assertSame(Proposta::STATO_PUBBLICATA, $proposta->fresh()->stato);
    }

    // ── Assemblea: il voto di chi passa a tesserato ──────────────────────

    public function test_il_presente_che_passa_a_tesserato_perde_voto_e_deleghe(): void
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->subMinutes(5),
            'max_deleghe_per_socio' => 2,
        ]);
        $votante = $this->socio();
        $delegante = $this->socio();
        $altro = $this->socio();
        foreach ([$votante, $delegante, $altro] as $s) {
            RiunionePartecipante::factory()->create([
                'associazione_id' => $this->associazione->id,
                'riunione_id' => $riunione->id,
                'socio_id' => $s->id,
                'carica_ruolo' => null,
                'avente_diritto_voto' => true,
                'stato' => $s->is($delegante) ? RiunionePartecipante::STATO_INVITATO : RiunionePartecipante::STATO_CONFERMATO,
            ]);
        }
        DelegaRiunione::create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $riunione->id,
            'delegante_socio_id' => $delegante->id,
            'delegato_socio_id' => $altro->id,
            'origine' => DelegaRiunione::ORIGINE_SEGRETERIA,
        ]);
        $voto = app(VotoAssembleaService::class);
        $this->assertTrue($voto->rappresentati($riunione, $votante)->has($votante->id));
        $this->assertTrue($voto->rappresentati($riunione, $altro)->has($delegante->id));

        // Il votante (presente) e il delegante diventano solo tesserati
        Socio::query()->withoutGlobalScopes()->whereKey([$votante->id, $delegante->id])->update(['qualifica' => Socio::QUALIFICA_TESSERATO]);

        // Anche prima di rigenerare l'elenco il servizio di voto li esclude
        $this->assertTrue($voto->rappresentati($riunione, $votante->fresh())->isEmpty());
        $this->assertFalse($voto->rappresentati($riunione, $altro)->has($delegante->id));
        $this->assertTrue($voto->rappresentati($riunione, $altro)->has($altro->id));

        app(AssembleaService::class)->generaAventiDiritto($riunione);

        $presenza = RiunionePartecipante::query()->where('riunione_id', $riunione->id)->where('socio_id', $votante->id)->sole();
        $this->assertSame(RiunionePartecipante::STATO_CONFERMATO, $presenza->stato, 'La presenza resta.');
        $this->assertFalse((bool) $presenza->avente_diritto_voto);
        $this->assertSame(0, DelegaRiunione::query()->where('riunione_id', $riunione->id)->count());
        $this->assertTrue((bool) RiunionePartecipante::query()->where('riunione_id', $riunione->id)->where('socio_id', $altro->id)->value('avente_diritto_voto'));
    }

    // ── Anno sociale della vista globale del super admin ────────────────

    public function test_vista_globale_del_super_admin_ad_anno_solare(): void
    {
        $this->aStagione();
        Carbon::setTestNow('2027-03-10 10:00:00');
        $super = Utente::factory()->superAdmin()->create(['associazione_id' => $this->associazione->id]);

        // Senza tenant in sessione le query sono globali: anno solare
        $this->actingAs($super);
        $this->assertFalse(AnnoSociale::delTenant()->stagionale());
        $this->assertSame(2027, AnnoSociale::delTenant()->corrente());

        // Con il tenant scelto vale la sua stagione
        session(['associazione_id' => $this->associazione->id]);
        $this->assertSame(2026, AnnoSociale::delTenant()->corrente());

        // L'admin dell'associazione usa sempre la stagione, anche senza sessione
        session()->forget('associazione_id');
        $this->actingAs($this->admin);
        $this->assertSame(2026, AnnoSociale::delTenant()->corrente());
    }

    // ── Campagna rinnovi: oggetto e testo con la stagione ───────────────

    public function test_email_della_campagna_con_la_stagione(): void
    {
        $this->aStagione();
        Carbon::setTestNow('2027-03-10 10:00:00');
        $socio = $this->socio(attributi: ['email' => 'atleta@example.test']);

        $this->come($this->admin)->post(route('campagna-rinnovi.invia'), ['socio_ids' => [$socio->id]])->assertSessionHas('success');

        $email = EmailQueue::allTenants()->where('socio_id', $socio->id)->sole();
        $this->assertSame('Rinnovo tesseramento 2026/27 — Polisportiva Revisione', $email->subject);
        $this->assertStringContainsString('per <strong>la stagione 2026/27</strong>', $email->body_html);
        $this->assertStringContainsString('la tua tessera 2026/27 sarà emessa', $email->body_html);
    }

    public function test_email_della_campagna_ad_anno_solare_invariata(): void
    {
        $socio = $this->socio(attributi: ['email' => 'socio@example.test']);

        $this->come($this->admin)->post(route('campagna-rinnovi.invia'), ['socio_ids' => [$socio->id]])->assertSessionHas('success');

        $email = EmailQueue::allTenants()->where('socio_id', $socio->id)->sole();
        $this->assertSame('Rinnovo tesseramento 2026 — Polisportiva Revisione', $email->subject);
        $this->assertStringContainsString('per <strong>l&#039;anno 2026</strong>', $email->body_html);
    }

    // ── Prolungamento delle tessere ──────────────────────────────────────

    public function test_il_prolungamento_riattiva_la_tessera_scaduta_e_non_la_sospesa(): void
    {
        $scaduta = Tessera::factory()->create(['socio_id' => $this->socio()->id, 'numero_tessera' => '20269101', 'anno_validita' => 2026, 'data_scadenza' => '2026-12-31', 'stato' => Tessera::STATO_SCADUTA]);
        $sospesa = Tessera::factory()->create(['socio_id' => $this->socio()->id, 'numero_tessera' => '20269102', 'anno_validita' => 2026, 'data_scadenza' => '2026-12-31', 'stato' => Tessera::STATO_SOSPESA]);
        $this->aStagione();

        $this->assertSame(2, app(ProlungaTessereStagione::class)->prolunga($this->associazione));

        $this->assertSame(Tessera::STATO_ATTIVA, $scaduta->fresh()->stato);
        $this->assertTrue($scaduta->fresh()->isValida());
        $this->assertSame(Tessera::STATO_SOSPESA, $sospesa->fresh()->stato);
        $this->assertSame('2027-08-31', $sospesa->fresh()->data_scadenza->toDateString());
    }

    public function test_il_prolungamento_non_accorcia_una_scadenza_cambiata_nel_frattempo(): void
    {
        $prima = Tessera::factory()->create(['socio_id' => $this->socio()->id, 'numero_tessera' => '20269201', 'anno_validita' => 2026, 'data_scadenza' => '2026-12-31']);
        $seconda = Tessera::factory()->create(['socio_id' => $this->socio()->id, 'numero_tessera' => '20269202', 'anno_validita' => 2026, 'data_scadenza' => '2026-12-31']);
        $this->aStagione();

        // Dopo la lettura del blocco, un amministratore allunga la seconda
        // tessera oltre la fine della stagione
        $fatto = false;
        Tessera::retrieved(function (Tessera $tessera) use ($seconda, &$fatto): void {
            if (! $fatto) {
                $fatto = true;
                DB::table('tessere')->where('id', $seconda->id)->update(['data_scadenza' => '2027-12-31']);
            }
        });

        $this->assertSame(1, app(ProlungaTessereStagione::class)->prolunga($this->associazione));
        $this->assertSame('2027-08-31', $prima->fresh()->data_scadenza->toDateString());
        $this->assertSame('2027-12-31', $seconda->fresh()->data_scadenza->toDateString());
    }

    // ── Tipo scadenza "stagione" conservato a modalità spenta ───────────

    public function test_spenta_la_modalita_la_stagione_salvata_resta_al_salvataggio(): void
    {
        $this->aStagione();
        $this->spegniAsd();

        // Configurazioni → Tesseramento: l'opzione salvata c'è ed è scelta
        $this->come($this->admin)->get(route('configurazioni.index', ['section' => 'tesseramento']))
            ->assertOk()
            ->assertSee('vale con la modalità ASD/SSD attiva');
        $this->post(route('configurazioni.tesseramento'), ['tipo_scadenza_default' => 'stagione', 'giorni_notifica_scadenza' => 45])
            ->assertSessionHasNoErrors();
        $this->assertSame('stagione', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);
        $this->assertSame(45, $this->associazione->fresh()->tesseramento()->giorni_notifica_scadenza);

        // Sezione ASD: la stagione salvata non vale finché la modalità è spenta
        $this->get(route('configurazioni.index', ['section' => 'asd']))
            ->assertOk()
            ->assertSee("finché la modalità è spenta tessere e quote seguono l'anno solare", false)
            ->assertDontSee('Tessere e quote seguono la stagione');

        // Form del super admin: una modifica anagrafica non la perde
        $super = Utente::factory()->superAdmin()->create();
        $this->actingAs($super)->get(route('associazioni.index', ['edit' => $this->associazione->id]))
            ->assertOk()->assertSee('Stagione sportiva (vale con la modalità ASD/SSD attiva)');
        $this->actingAs($super)->put(route('associazioni.update', $this->associazione), [
            'nome' => $this->associazione->nome,
            'email' => $this->associazione->email,
            'telefono' => '0123456789',
            'tipo_scadenza_default' => 'stagione',
            'giorni_notifica_scadenza' => 30,
            'attiva' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame('stagione', $this->associazione->fresh()->tesseramento()->tipo_scadenza_default);

        // Finché la modalità è spenta vale l'anno solare; riaccesa torna la stagione
        $this->assertFalse(AnnoSociale::per($this->associazione->fresh())->stagionale());
        $this->attivaAsd($this->associazione->fresh());
        $this->assertTrue(AnnoSociale::per($this->associazione->fresh())->stagionale());
    }

    // ── Tesseramenti sportivi: colonna, form ed export ──────────────────

    public function test_ente_nome_contiene_l_etichetta_piu_lunga_dell_affiliazione(): void
    {
        $sql = file_get_contents(database_path('installer/schema.sql'));
        $this->assertMatchesRegularExpression('/`ente_nome` varchar\((\d+)\)/', $sql);
        preg_match('/`ente_nome` varchar\((\d+)\)/', $sql, $m);
        // sigla (20) + " - " + nome (150)
        $this->assertGreaterThanOrEqual(173, (int) $m[1]);

        $migrazione = file_get_contents(database_path('migrations/2026_12_10_100200_create_tesseramenti_sportivi_table.php'));
        $this->assertStringContainsString("string('ente_nome', {$m[1]})", $migrazione);
    }

    public function test_il_form_dopo_un_errore_conserva_i_valori_inviati(): void
    {
        $socio = $this->socio();
        $inattiva = AffiliazioneSportiva::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'eps', 'nome' => 'Ente Vecchio', 'sigla' => 'EV', 'attiva' => false]);
        $attiva = AffiliazioneSportiva::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'eps', 'nome' => 'Ente Nuovo', 'sigla' => 'EN', 'attiva' => true]);
        $tesseramento = TesseramentoSportivo::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'affiliazione_id' => $inattiva->id,
            'ente_nome' => 'EV - Ente Vecchio', 'qualifica_sportiva' => 'atleta', 'agonista' => false, 'stagione' => 2026,
        ]);
        $scheda = route('soci.show', [$socio, 'tab' => 'sport']);

        // Creazione fallita: _tesseramento_id vuoto diventa null, il form si riapre con i valori
        $this->come($this->admin)->from($scheda)->post(route('soci.tesseramenti-sportivi.store', $socio), [
            '_form' => 'tesseramento_sportivo', '_tesseramento_id' => '', 'ente_nome' => 'Federazione Scritta A Mano',
            'qualifica_sportiva' => 'atleta', 'stagione' => 1999,
        ])->assertSessionHasErrors('stagione');
        $this->get($scheda)->assertOk()->assertSee('value="Federazione Scritta A Mano"', false);

        // Modifica fallita: scelta un'altra affiliazione, l'inattiva non torna selezionata
        $this->from($scheda)->put(route('soci.tesseramenti-sportivi.update', [$socio, $tesseramento]), [
            '_form' => 'tesseramento_sportivo', '_tesseramento_id' => $tesseramento->id, 'affiliazione_id' => $attiva->id,
            'qualifica_sportiva' => 'atleta', 'stagione' => 1999,
        ])->assertSessionHasErrors('stagione');
        $html = $this->get($scheda)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$attiva->id.'"\s+selected/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option value="'.$inattiva->id.'"\s+selected/', $html);

        // Modifica fallita: "Altro ente" con un nome scritto, il nome resta
        $this->from($scheda)->put(route('soci.tesseramenti-sportivi.update', [$socio, $tesseramento]), [
            '_form' => 'tesseramento_sportivo', '_tesseramento_id' => $tesseramento->id, 'affiliazione_id' => '',
            'ente_nome' => 'Ente Riscritto', 'qualifica_sportiva' => 'atleta', 'stagione' => 1999,
        ])->assertSessionHasErrors('stagione');
        $this->get($scheda)->assertOk()->assertSee('value="Ente Riscritto"', false);
    }

    public function test_l_export_dei_tesseramenti_non_fa_una_query_per_riga(): void
    {
        foreach (range(1, 12) as $i) {
            $socio = $this->socio(attributi: ['cognome' => 'Uguale', 'nome' => 'Nome']);
            TesseramentoSportivo::query()->withoutGlobalScopes()->create([
                'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'ente_nome' => 'FIPAV',
                'numero_tessera' => sprintf('N-%02d', $i), 'qualifica_sportiva' => 'atleta', 'agonista' => false, 'stagione' => 2026,
            ]);
        }

        $this->come($this->admin);
        DB::enableQueryLog();
        $csv = $this->get('/tesseramenti-sportivi/export?stagione=2026')->assertOk()->streamedContent();
        // Letture dei soci dell'export: una per blocco, non una per riga
        $query = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from "soci" where "soci"."id"'))->count();
        DB::disableQueryLog();

        $this->assertSame(13, substr_count(trim($csv), "\n") + 1, 'Intestazione e 12 righe.');
        foreach (range(1, 12) as $i) {
            $this->assertStringContainsString(sprintf('N-%02d', $i), $csv);
        }
        $this->assertSame(1, $query, "Letture dei soci: {$query}");
    }

    // ── Storico tesseramento: presenze nella stagione ───────────────────

    public function test_lo_storico_raggruppa_le_presenze_per_stagione(): void
    {
        $this->aStagione();
        $socio = $this->socio();
        foreach (['2026-10-10', '2027-03-15', '2027-09-05'] as $data) {
            $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'data_evento' => $data]);
            EventoPartecipante::create([
                'associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'socio_id' => $socio->id,
                'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO, 'data_conferma' => $data,
            ]);
        }

        $presenze = app(StoricoTesseramentoService::class)->timeline($socio)->pluck('presenze', 'anno')->all();

        // Ottobre 2026 e marzo 2027: stagione 2026/27; settembre 2027: 2027/28
        $this->assertSame([2027 => 1, 2026 => 2], $presenze);

        // Ad anno solare: 2026 e 2027
        $this->spegniAsd();
        $presenze = app(StoricoTesseramentoService::class)->timeline($socio->fresh())->pluck('presenze', 'anno')->all();
        $this->assertSame([2027 => 2, 2026 => 1], $presenze);
    }
}
