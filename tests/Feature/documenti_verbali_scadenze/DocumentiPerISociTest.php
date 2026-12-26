<?php

namespace Tests\Feature\DocumentiVerbaliScadenze;

use App\Http\Controllers\Membri\DocumentiSociController;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Documento;
use App\Models\Quota;
use App\Models\RichiestaConsultazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Tutela;
use App\Models\Utente;
use App\Models\Verbale;
use App\Notifications\Struttura\ConsultazioneNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Settings\ConsultazioneSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Documenti e verbali per i soci, richieste di vedere i libri sociali, copia a tempo. */
class DocumentiPerISociTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('media_private');
        Notification::fake();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->admin = $this->admin($this->associazione->id);
        $this->socio = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri', 'email' => 'anna@example.com']);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function socio(array $altro = []): Socio
    {
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
    }

    /** @param  array<string, mixed>  $altro */
    private function documento(string $nome, array $altro = [], ?Associazione $associazione = null): Documento
    {
        $documento = Documento::allTenants()->create($altro + ['associazione_id' => ($associazione ?? $this->associazione)->id, 'nome_file' => $nome, 'percorso_file' => '']);
        $documento->addMedia(UploadedFile::fake()->createWithContent($nome, 'contenuto di '.$nome))->toMediaCollection(Documento::COLLEZIONE_FILE);

        return $documento;
    }

    /** @param  array<string, mixed>  $altro */
    private function verbale(array $altro = []): Verbale
    {
        return Verbale::allTenants()->create($altro + ['associazione_id' => $this->associazione->id, 'titolo' => 'Assemblea di primavera', 'data_riunione' => '2026-04-20', 'tipo_riunione' => 'Assemblea Ordinaria', 'deliberazioni' => 'Approvato il rendiconto.', 'approvato' => true]);
    }

    private function admin(string $associazioneId): Utente
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazioneId]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);

        return $admin;
    }

    private function come(Utente|Socio|Account $chi): static
    {
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');
        $this->flushSession();
        $guardia = match (true) {
            $chi instanceof Utente => 'web',
            $chi instanceof Socio => 'socio',
            default => 'account',
        };

        // Come in una richiesta vera: niente impostazioni lette prima
        $chi->unsetRelations();

        return $this->actingAs($chi, $guardia)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    private function esci(): void
    {
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');
        $this->flushSession();
    }

    /** @param  array<string, mixed>  $altro */
    private function accendi(array $altro = []): void
    {
        $this->come($this->admin)->put(route('consultazioni.impostazioni'), $altro + ['attiva' => '1', 'giorni_risposta' => '15', 'copia_ammessa' => '1', 'giorni_copia' => '5'])
            ->assertSessionHasNoErrors()->assertRedirect(route('consultazioni.index'));
    }

    private function richiesta(string $libro = 'assemblee'): RichiestaConsultazione
    {
        $this->come($this->socio)->post(route('area-soci.consultazioni.store'), ['libro' => $libro, 'dettagli' => 'Ultimo anno'])->assertSessionHas('success');

        return RichiestaConsultazione::allTenants()->where('libro', $libro)->latest()->firstOrFail();
    }

    /** @param  array<string, mixed>  $dati */
    private function rispondi(RichiestaConsultazione $richiesta, array $dati): TestResponse
    {
        return $this->come($this->admin)->put(route('consultazioni.update', $richiesta), $dati + ['letta_il' => $richiesta->fresh()->updated_at->getTimestamp()]);
    }

    public function test_tre_livelli_e_un_documento_per_i_soci_non_esce_dal_sito(): void
    {
        $interno = $this->documento('interno.pdf');
        $perSoci = $this->documento('regolamento-soci.pdf', ['categoria' => 'Regolamenti']);
        $pubblico = $this->documento('statuto.pdf', ['pubblico' => true, 'categoria_pubblica' => 'statuto']);
        $altrui = $this->documento('altrui.pdf', ['visibile_ai_soci' => true], Associazione::factory()->create());

        // Il link creato quando era interno smette di funzionare
        $this->come($this->admin)->post(route('documenti.link-temporaneo', $perSoci))->assertSessionHas('link_temporaneo');
        $vecchioLink = session('link_temporaneo');
        $this->post(route('documenti.visibilita', $perSoci), ['visibile_ai_soci' => '1'])->assertSessionHas('success');
        $this->post(route('documenti.link-temporaneo', $perSoci))->assertSessionHas('error')->assertSessionMissing('link_temporaneo');
        $this->get(route('documenti.index'))->assertOk()->assertSee('Per i soci');

        $this->esci();
        $this->get($vecchioLink)->assertNotFound();
        $slug = $this->associazione->slug;
        $this->get("/a/$slug/trasparenza")->assertOk()->assertSee('statuto.pdf')->assertDontSee('regolamento-soci.pdf')->assertDontSee('interno.pdf');
        $this->get("/a/$slug/trasparenza.json")->assertOk()->assertDontSee('regolamento-soci.pdf');
        $this->get("/a/$slug/trasparenza/{$perSoci->id}/download")->assertNotFound();
        $this->get('/sitemap.xml')->assertDontSee($perSoci->id);

        $this->come($this->socio)->get(route('area-soci.documenti'))->assertOk()
            ->assertSee('regolamento-soci.pdf')->assertSee('Regolamenti')->assertSee('statuto.pdf')->assertDontSee('interno.pdf')->assertDontSee('altrui.pdf');
        $this->get(route('area-soci.documenti.download', $perSoci))->assertOk()->assertDownload('regolamento-soci.pdf');
        $this->get(route('area-soci.documenti.download', $pubblico))->assertOk();
        $this->get(route('area-soci.documenti.download', $interno))->assertNotFound();
        $this->get(route('area-soci.documenti.download', $altrui))->assertNotFound();
    }

    public function test_il_livello_pubblico_toglie_quello_per_i_soci(): void
    {
        $documento = $this->documento('bilancio.pdf', ['visibile_ai_soci' => true]);
        $this->come($this->admin)->post(route('documenti.trasparenza', $documento), ['categoria_pubblica' => 'bilancio']);
        $this->assertTrue($documento->fresh()->pubblico);
        $this->assertFalse($documento->fresh()->visibile_ai_soci);

        $this->post(route('documenti.visibilita', $documento), ['visibile_ai_soci' => '1'])->assertSessionHas('warning');
        // Tolto dal sito torna interno, non «per i soci»
        $this->post(route('documenti.trasparenza', $documento));
        $this->come($this->socio)->get(route('area-soci.documenti'))->assertDontSee('bilancio.pdf');
    }

    public function test_chi_non_e_socio_non_entra(): void
    {
        $documento = $this->documento('per-soci.pdf', ['visibile_ai_soci' => true]);
        $this->get(route('area-soci.documenti'))->assertRedirect(route('area-soci.login'));

        $this->come($this->socio);
        $this->socio->update(['stato' => Socio::STATO_RADIATO]);
        $this->get(route('area-soci.documenti.download', $documento))->assertRedirect(route('area-soci.login'));

        // L'account del sito resta attivo anche dopo la cessazione
        $account = Account::factory()->verificato()->collegatoASocio($this->socio)->create(['associazione_id' => $this->associazione->id]);
        $slug = $this->associazione->slug;
        $this->come($account->fresh())->get("/a/$slug/account/documenti")->assertNotFound();
        $this->get("/a/$slug/account/documenti/{$documento->id}/download")->assertNotFound();
        $this->socio->update(['stato' => Socio::STATO_ATTIVO]);
        $this->come($account->fresh())->get("/a/$slug/account/documenti")->assertOk()->assertSee('per-soci.pdf');
        $this->get("/a/$slug/account/documenti/{$documento->id}/download")->assertOk();
    }

    public function test_verbale_di_assemblea_approvato_e_solo_finche_non_si_modifica(): void
    {
        $verbale = $this->verbale();
        $direttivo = $this->verbale(['titolo' => 'Direttivo di maggio', 'tipo_riunione' => 'Consiglio Direttivo']);
        $bozza = $this->verbale(['titolo' => 'Bozza', 'approvato' => false]);

        $this->come($this->socio)->get(route('area-soci.verbali.pdf', $verbale))->assertNotFound();
        $this->come($this->admin)->post(route('verbali.visibilita', $verbale), ['visibile_ai_soci' => '1'])->assertSessionHas('success');
        $this->post(route('verbali.visibilita', $direttivo), ['visibile_ai_soci' => '1'])->assertSessionHas('error');
        $this->post(route('verbali.visibilita', $bozza), ['visibile_ai_soci' => '1'])->assertSessionHas('error');
        $this->get(route('verbali.index'))->assertOk()->assertSee('Per i soci');
        // La segreteria legge i nomi degli allegati, i soci no: restano riservati
        $verbale->addMediaFromString('Bilancio')->usingFileName('bilancio-riservato.txt')->toMediaCollection(Verbale::COLLEZIONE_ALLEGATI);
        $allegati = null;
        View::composer('documenti-verbali-scadenze.verbali.pdf', function ($vista) use (&$allegati): void {
            $allegati = $vista->getData()['allegati'];
        });
        $this->get(route('verbali.pdf', $verbale))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertCount(1, $allegati);

        $this->come($this->socio)->get(route('area-soci.documenti'))->assertSee('Assemblea di primavera')->assertDontSee('Direttivo di maggio')->assertDontSee('Bozza');
        $this->get(route('area-soci.verbali.pdf', $verbale))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame([], $allegati);
        $this->get(route('area-soci.verbali.pdf', $direttivo))->assertNotFound();

        $this->come($this->admin)->put(route('verbali.update', $verbale), ['titolo' => 'Assemblea di primavera', 'data_riunione' => '2026-04-20', 'tipo_riunione' => 'Assemblea Ordinaria', 'deliberazioni' => 'Testo diverso.'])->assertSessionHasNoErrors();
        $this->assertFalse($verbale->fresh()->visibile_ai_soci);
        // Riapprovato, va mostrato di nuovo a mano
        $this->post(route('verbali.approva', $verbale));
        $this->come($this->socio)->get(route('area-soci.verbali.pdf', $verbale))->assertNotFound();
    }

    public function test_richiesta_con_termine_appuntamento_e_doppio_invio(): void
    {
        $this->come($this->socio)->post(route('area-soci.consultazioni.store'), ['libro' => 'soci'])->assertNotFound();
        $this->accendi();
        $richiesta = $this->richiesta('soci');
        $this->assertSame('2026-11-25', $richiesta->entro_il->toDateString());
        $this->assertSame('Anna Neri', $richiesta->richiedente);
        Notification::assertSentTo($this->admin, ConsultazioneNotification::class);
        $this->post(route('area-soci.consultazioni.store'), ['libro' => 'soci'])->assertSessionHas('warning');
        $this->post(route('area-soci.consultazioni.store'), ['libro' => 'inventato'])->assertSessionHasErrors('libro');
        $this->assertSame(1, RichiestaConsultazione::allTenants()->count());

        // Oltre il termine si vede, e nello scadenzario c'era
        $this->come($this->admin)->get(route('consultazioni.index'))->assertSee('Entro il 25/11/2026')->assertDontSee('In ritardo');
        $this->get(route('scadenzario.index', ['tipo' => 'consultazione']))->assertOk()->assertSee('Libro dei soci — Anna Neri');
        Carbon::setTestNow('2026-11-26 10:00:00');
        $this->get(route('consultazioni.index'))->assertSee('In ritardo: entro il 25/11/2026');

        // Il libro dei soci non si dà mai in copia
        $this->get(route('consultazioni.show', $richiesta))->assertOk()->assertDontSee('Copia a tempo');
        $this->rispondi($richiesta, ['esito' => 'copia', 'verbale_id' => $this->verbale()->id, 'giorni' => 5])->assertSessionHasErrors('esito');
        $this->rispondi($richiesta, ['esito' => 'appuntamento'])->assertSessionHasErrors('appuntamento_il');
        $this->rispondi($richiesta, ['esito' => 'respinta'])->assertSessionHasErrors('risposta');
        $letta = $richiesta->fresh()->updated_at->getTimestamp();
        $this->rispondi($richiesta, ['esito' => 'appuntamento', 'appuntamento_il' => '2026-12-01T17:30', 'risposta' => 'Porta un documento.'])->assertSessionHasNoErrors();
        Notification::assertSentTo(new AnonymousNotifiable, ConsultazioneNotification::class, fn ($n, array $canali, AnonymousNotifiable $a): bool => $a->routes['mail'] === 'anna@example.com'
            && str_contains($n->toMail($a)->render(), '01/12/2026 alle 17:30'));

        // Chi aveva la pagina aperta da prima non scavalca la risposta
        $this->rispondi($richiesta, ['esito' => 'respinta', 'risposta' => 'No', 'letta_il' => $letta])->assertSessionHasErrors('esito');
        $this->assertSame('appuntamento', $richiesta->fresh()->esito);
        $this->come($this->socio)->get(route('area-soci.documenti'))->assertSee('Ti aspettiamo il 01/12/2026 alle 17:30.')->assertSee('Porta un documento.');
    }

    public function test_copia_a_tempo_marcata_che_scade_e_vale_solo_per_un_socio(): void
    {
        $this->accendi();
        $verbale = $this->verbale();
        $direttivo = $this->verbale(['titolo' => 'Direttivo', 'tipo_riunione' => 'Consiglio Direttivo']);
        $richiesta = $this->richiesta();
        $this->rispondi($richiesta, ['esito' => 'copia', 'verbale_id' => $direttivo->id, 'giorni' => 5])->assertSessionHasErrors('verbale_id');
        $this->rispondi($richiesta, ['esito' => 'copia', 'verbale_id' => $verbale->id, 'giorni' => 5])->assertSessionHasNoErrors();

        $link = null;
        Notification::assertSentTo(new AnonymousNotifiable, ConsultazioneNotification::class, function ($n, array $canali, AnonymousNotifiable $a) use (&$link): bool {
            $link = $n->toMail($a)->actionUrl;

            return true;
        });
        $marca = null;
        View::composer('documenti-verbali-scadenze.verbali.pdf', function ($vista) use (&$marca): void {
            $marca = $vista->getData()['copiaPer'];
        });
        $this->esci();
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('Copia per Anna Neri', (string) $marca);
        $this->come($this->socio)->get(route('area-soci.documenti'))->assertSee('Apri la copia');
        // Il link non apre altro: senza firma o cambiato non vale
        $this->esci();
        $this->get(route('consultazioni.copia', $richiesta->id))->assertForbidden();

        $this->socio->update(['stato' => Socio::STATO_RADIATO]);
        $this->get($link)->assertNotFound();
        $this->socio->update(['stato' => Socio::STATO_ATTIVO]);
        $this->get($link)->assertOk();
        $verbale->update(['approvato' => false]);
        $this->get($link)->assertNotFound();
        $verbale->update(['approvato' => true]);

        Carbon::setTestNow('2026-11-15 10:01:00');
        $this->get($link)->assertForbidden();
        $this->get(URL::temporarySignedRoute('consultazioni.copia', now()->addYear(), ['id' => $richiesta->id]))->assertNotFound();
        $this->come($this->socio)->get(route('area-soci.documenti'))->assertDontSee('Apri la copia')->assertSee('La copia non è più disponibile.');
    }

    public function test_il_tutore_chiede_per_il_minorenne_e_perde_la_copia_con_la_tutela(): void
    {
        $this->accendi();
        $verbale = $this->verbale(['visibile_ai_soci' => true]);
        $figlio = $this->socio(['nome' => 'Leo', 'cognome' => 'Blu', 'data_nascita' => '2015-05-05', 'email' => null]);
        $tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ugo', 'cognome' => 'Blu', 'email' => 'ugo@example.com']);
        $tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $tutore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);
        $base = "/a/{$this->associazione->slug}/account/tutele/{$tutela->id}";

        // Un tutore che non è socio non ha una pagina sua
        $this->come($tutore)->get("/a/{$this->associazione->slug}/account/documenti")->assertNotFound();
        $this->get("$base/documenti")->assertOk()->assertSee('Assemblea di primavera');
        $this->get("$base/verbali/{$verbale->id}/pdf")->assertOk();
        $this->post("$base/consultazioni", ['libro' => 'assemblee'])->assertRedirect(url("$base/documenti"));
        $richiesta = RichiestaConsultazione::allTenants()->sole();
        $this->assertSame([$figlio->id, $tutore->id, 'Ugo Blu (per Leo Blu)'], [$richiesta->socio_id, $richiesta->account_id, $richiesta->richiedente]);

        $this->rispondi($richiesta, ['esito' => 'copia', 'verbale_id' => $verbale->id, 'giorni' => 5])->assertSessionHasNoErrors();
        Notification::assertSentTo(new AnonymousNotifiable, ConsultazioneNotification::class, fn ($n, array $canali, AnonymousNotifiable $a): bool => $a->routes['mail'] === 'ugo@example.com');
        $link = URL::temporarySignedRoute('consultazioni.copia', now()->addDay(), ['id' => $richiesta->id]);
        $this->esci();
        $this->get($link)->assertOk();
        $tutela->update(['revocata_at' => now()]);
        $this->get($link)->assertNotFound();
        $this->come($tutore)->get("$base/documenti")->assertNotFound();
    }

    public function test_due_tutori_dello_stesso_minorenne_non_leggono_le_richieste_l_uno_dell_altro(): void
    {
        $this->accendi();
        $verbale = $this->verbale();
        $figlio = $this->socio(['nome' => 'Leo', 'cognome' => 'Blu', 'data_nascita' => '2011-05-05']);
        [$ugo, $ada] = array_map(function (string $nome) use ($figlio): array {
            $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Blu', 'email' => strtolower($nome).'@example.com']);
            $tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);

            return [$account, "/a/{$this->associazione->slug}/account/tutele/{$tutela->id}"];
        }, ['Ugo', 'Ada']);

        $this->come($ugo[0])->post($ugo[1].'/consultazioni', ['libro' => 'assemblee', 'dettagli' => 'Motivo riservato'])->assertSessionHas('success');
        $richiesta = RichiestaConsultazione::allTenants()->sole();
        $this->rispondi($richiesta, ['esito' => 'copia', 'verbale_id' => $verbale->id, 'giorni' => 5, 'risposta' => 'Risposta riservata'])->assertSessionHasNoErrors();

        $this->come($ugo[0])->get($ugo[1].'/documenti')->assertSee('Motivo riservato')->assertSee('Risposta riservata')->assertSee('Apri la copia');
        // L'altro tutore e il minorenne sanno solo che c'è e a che punto è
        foreach ([$this->come($ada[0])->get($ada[1].'/documenti'), $this->come($figlio)->get(route('area-soci.documenti'))] as $pagina) {
            $pagina->assertOk()->assertSee('Verbali delle assemblee')->assertSee('Copia a tempo')->assertSee('Inviata il 10/11/2026')
                ->assertDontSee('Motivo riservato')->assertDontSee('Risposta riservata')->assertDontSee('Apri la copia')->assertDontSee('condivisi/copie')->assertDontSee('Ugo');
        }
        $dati = app(DatiPersonali::class)->socio($figlio)['richieste_di_consultazione'][0];
        $this->assertArrayNotHasKey('dettagli', $dati);
        $this->assertArrayNotHasKey('richiedente', $dati);

        // Se l'account sparisce, la richiesta non diventa del minorenne e la copia si chiude
        $richiesta->update(['account_id' => null]);
        $this->assertFalse($richiesta->fresh()->copiaAperta());
        $this->come($figlio)->get(route('area-soci.documenti'))->assertDontSee('Risposta riservata');
    }

    public function test_il_socio_ritrova_le_sue_richieste_dall_area_soci_e_dall_account(): void
    {
        $this->accendi();
        $account = Account::factory()->verificato()->collegatoASocio($this->socio)->create(['associazione_id' => $this->associazione->id]);
        $sito = "/a/{$this->associazione->slug}/account";
        $this->come($this->socio)->post(route('area-soci.consultazioni.store'), ['libro' => 'soci', 'dettagli' => 'Chiesto dall area soci'])->assertSessionHas('success');
        $this->come($account)->post("$sito/consultazioni", ['libro' => 'direttivo', 'dettagli' => 'Chiesto dal sito'])->assertSessionHas('success');

        $this->get("$sito/documenti")->assertSee('Chiesto dall area soci')->assertSee('Chiesto dal sito');
        $this->come($this->socio)->get(route('area-soci.documenti'))->assertSee('Chiesto dall area soci')->assertSee('Chiesto dal sito');

        // Chiuso l'account del sito, risposta e copia restano nell'area soci
        $richiesta = RichiestaConsultazione::allTenants()->where('libro', 'direttivo')->sole();
        $direttivo = $this->verbale(['titolo' => 'Direttivo', 'tipo_riunione' => 'Consiglio Direttivo']);
        $this->rispondi($richiesta, ['esito' => 'copia', 'verbale_id' => $direttivo->id, 'giorni' => 5, 'risposta' => 'Ecco il verbale.'])->assertSessionHasNoErrors();
        $spedito = DocumentiSociController::linkCopia($richiesta->fresh());
        $this->esci();
        $this->get($spedito)->assertOk();
        $account->fresh()->anonimizza();
        // Il link spedito a quell'account non vale più, nemmeno ritoccato
        $this->get($spedito)->assertNotFound();
        $this->get($spedito.'&da=area-soci')->assertForbidden();
        $pagina = $this->come($this->socio)->get(route('area-soci.documenti'))->assertSee('Chiesto dal sito')->assertSee('Ecco il verbale.')
            ->assertSee('Apri la copia')->assertDontSee('Inviata da un\'altra persona');
        $this->assertSame(1, preg_match('#href="([^"]*da=area-soci[^"]*)"#', (string) $pagina->getContent(), $trovato));
        $this->get(html_entity_decode($trovato[1]))->assertOk();
    }

    public function test_la_copia_e_completa_anche_da_un_browser_entrato_altrove(): void
    {
        $this->accendi();
        $verbale = $this->verbale();
        $verbale->firmatari()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'ruolo' => 'Presidente', 'firmato_at' => now()]);
        $figlio = $this->socio(['nome' => 'Leo', 'cognome' => 'Blu', 'data_nascita' => '2015-05-05']);
        $tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $tutore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);
        $copia = ['associazione_id' => $this->associazione->id, 'libro' => 'assemblee', 'esito' => RichiestaConsultazione::ESITO_COPIA, 'verbale_id' => $verbale->id, 'copia_scade_il' => now()->addDay(), 'chiusa_il' => now()];
        $delSocio = RichiestaConsultazione::allTenants()->create($copia + ['socio_id' => $this->socio->id, 'richiedente' => 'Anna Neri', 'da_tutore' => false]);
        $delTutore = RichiestaConsultazione::allTenants()->create($copia + ['socio_id' => $figlio->id, 'account_id' => $tutore->id, 'richiedente' => 'Ugo Blu', 'da_tutore' => true]);

        $firme = [];
        View::composer('documenti-verbali-scadenze.verbali.pdf', function ($vista) use (&$firme): void {
            $firme[] = $vista->getData()['verbale']->firmatari->map->nominativo->all();
        });
        $this->come($this->admin(Associazione::factory()->create()->id));
        foreach ([$delSocio, $delTutore] as $richiesta) {
            $this->get(URL::temporarySignedRoute('consultazioni.copia', now()->addDay(), ['id' => $richiesta->id]))->assertOk();
        }
        $this->assertSame([['Anna Neri'], ['Anna Neri']], $firme);
    }

    public function test_un_tutore_che_e_anche_operatore_di_un_altra_sede_vede_il_minorenne(): void
    {
        $this->accendi();
        [$nord, $sud] = array_map(fn (string $nome) => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $nome]), ['Nord', 'Sud']);
        $figlio = $this->socio(['nome' => 'Leo', 'cognome' => 'Blu', 'data_nascita' => '2015-05-05', 'sede_id' => $sud->id]);
        $tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $tutore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assegnaSedi([$nord->id]);

        // Stesso browser: gestionale e account del sito aperti insieme
        $this->come($tutore)->actingAs($operatore, 'web');
        $base = "/a/{$this->associazione->slug}/account/tutele";
        $this->get($base)->assertOk()->assertSee('Leo Blu');
        $this->get("$base/{$tutela->id}")->assertOk()->assertSee('Leo Blu');
        $this->get("$base/{$tutela->id}/documenti")->assertOk();

        // Tessera e quota si trovano: chi è in regola non rinnova due volte
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $figlio->id, 'anno' => 2026, 'data_pagamento' => '2026-01-10']);
        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $figlio->id, 'anno_validita' => 2026]);
        $this->get("$base/{$tutela->id}")->assertOk()->assertDontSee("$base/{$tutela->id}/rinnova", false);
        $this->post("$base/{$tutela->id}/rinnova");
        $this->assertSame(1, Quota::allTenants()->withoutGlobalScopes()->where('socio_id', $figlio->id)->count());

        // Nel gestionale il limite resta
        $this->come($operatore)->get(route('soci.show', $figlio))->assertNotFound();
    }

    public function test_la_scritta_della_copia_sta_sotto_il_testo(): void
    {
        $verbale = $this->verbale(['deliberazioni' => implode("\n", array_fill(0, 120, 'Riga della deliberazione.'))]);
        $dati = ['verbale' => $verbale->load('firmatari'), 'associazione' => $this->associazione, 'verifica' => null, 'cambiato' => false, 'allegati' => []];
        $margine = fn (?string $per): bool => str_contains(view('documenti-verbali-scadenze.verbali.pdf', $dati + ['copiaPer' => $per])->render(), '@page { margin-bottom');
        $this->assertSame([true, false], [$margine('Copia per Anna Neri'), $margine(null)]);
    }

    public function test_permessi_e_altra_associazione(): void
    {
        $this->accendi();
        $documento = $this->documento('interno.pdf');
        $verbale = $this->verbale();
        $richiesta = $this->richiesta();

        $altra = Associazione::factory()->create();
        $estraneo = $this->admin($altra->id);
        $this->come($estraneo)->get(route('consultazioni.index'))->assertOk()->assertDontSee('Anna Neri');
        $this->get(route('consultazioni.show', $richiesta))->assertNotFound();
        $this->put(route('consultazioni.update', $richiesta), ['esito' => 'respinta'])->assertNotFound();
        $this->post(route('documenti.visibilita', $documento), ['visibile_ai_soci' => '1'])->assertNotFound();
        $this->post(route('verbali.visibilita', $verbale), ['visibile_ai_soci' => '1'])->assertNotFound();

        // Il consigliere legge ma non risponde; chi vede una sola sede non gestisce i libri di tutti
        $consigliere = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'consigliere']);
        $consigliere->assignRole('consigliere');
        $this->come($consigliere)->get(route('consultazioni.show', $richiesta))->assertOk()->assertDontSee('Salva e avvisa');
        $this->put(route('consultazioni.update', $richiesta), ['esito' => 'respinta', 'risposta' => 'No'])->assertForbidden();
        $this->put(route('consultazioni.impostazioni'), ['giorni_copia' => 5])->assertForbidden();
        $this->post(route('documenti.visibilita', $documento), ['visibile_ai_soci' => '1'])->assertForbidden();

        $limitato = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'segretario']);
        $limitato->assignRole('segretario');
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $limitato->sedi()->attach(Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id);
        $this->come($limitato->fresh())->get(route('consultazioni.index'))->assertForbidden();
    }

    public function test_dati_personali_unione_e_riduzione(): void
    {
        $this->accendi();
        $richiesta = $this->richiesta();
        $dati = app(DatiPersonali::class)->socio($this->socio);
        $this->assertSame('Ultimo anno', $dati['richieste_di_consultazione'][0]['dettagli']);

        $principale = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri']);
        $this->come($this->admin);
        app(MergeSociService::class)->merge($principale, $this->socio);
        $this->assertSame($principale->id, $richiesta->fresh()->socio_id);

        app(AnonimizzaSocio::class)->riduci($principale->fresh());
        $this->assertNull($richiesta->fresh());
        $this->assertFalse($this->associazione->fresh()->impostazioni(ConsultazioneSettings::class)->giorni_risposta === null);
    }
}
