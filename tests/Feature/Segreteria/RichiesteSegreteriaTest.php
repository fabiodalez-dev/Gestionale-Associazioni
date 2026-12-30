<?php

namespace Tests\Feature\Segreteria;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\MessaggioSegreteria;
use App\Models\RegolaConservazione;
use App\Models\RichiestaSegreteria;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Segreteria\MessaggioSegreteriaNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\ArchivioDatiPersonali;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Services\Segreteria\RichiesteSegreteria;
use App\Settings\SegreteriaSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/** «Scrivi alla segreteria»: chi scrive, chi risponde, chi se ne occupa. */
class RichiesteSegreteriaTest extends TestCase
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
        $this->travelTo('2027-03-01 09:00:00');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        // Un cognome a caso può essere contenuto in una parola della pagina: «Conte» in «Contenuto»
        $this->admin = $this->staff(Utente::RUOLO_ADMIN_ASSOCIAZIONE, ['nome' => 'Ottavia', 'cognome' => 'Quagliarella']);
        $this->socio = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri', 'email' => 'anna@example.com']);
        $this->associazione->impostazioni(SegreteriaSettings::class)->aggiorna(['attiva' => true]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(array $dati = []): Socio
    {
        return Socio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
    }

    /** @param  array<string, mixed>  $dati */
    private function staff(string $ruolo, array $dati = []): Utente
    {
        $fabbrica = $ruolo === Utente::RUOLO_ADMIN_ASSOCIAZIONE ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore();
        $utente = $fabbrica->create($dati + ['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function come(Utente|Socio|Account $chi): static
    {
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');
        $this->flushSession();
        $chi->unsetRelations();

        return $this->actingAs($chi, match (true) {
            $chi instanceof Utente => 'web', $chi instanceof Socio => 'socio', default => 'account'
        })->withSession(['associazione_id' => $chi->associazione_id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function scrive(array $dati = [], ?Socio $socio = null): RichiestaSegreteria
    {
        // Due richieste nello stesso secondo hanno la stessa data: si cerca quella che prima non c'era
        $prima = RichiestaSegreteria::allTenants()->withoutGlobalScope('sede')->pluck('id');
        $this->come($socio ?? $this->socio)->post(route('area-soci.segreteria.store'), $dati + ['argomento' => 'documenti', 'oggetto' => 'Dichiarazione', 'testo' => 'Mi serve una dichiarazione.'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        return RichiestaSegreteria::allTenants()->withoutGlobalScope('sede')->whereNotIn('id', $prima)->sole();
    }

    /** @return array{0: Socio, 1: Account, 2: Tutela} */
    private function figlio(string $email): array
    {
        $figlio = $this->socio(['nome' => 'Leo', 'cognome' => 'Neri', 'data_nascita' => '2015-05-05', 'email' => 'leo@example.com']);
        $tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => $email]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $tutore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);

        return [$figlio, $tutore, $tutela];
    }

    private function avvisati(string $email): int
    {
        return Notification::sent(new AnonymousNotifiable, MessaggioSegreteriaNotification::class, fn ($n, array $canali, AnonymousNotifiable $a): bool => $a->routes['mail'] === $email)->count();
    }

    public function test_spento_di_base_e_si_accende_dal_pannello(): void
    {
        $altra = Associazione::factory()->create();
        $this->assertFalse($altra->impostazioni(SegreteriaSettings::class)->attiva);

        $this->come($this->admin)->put(route('segreteria.impostazioni'), ['istruzioni' => 'Rispondiamo il martedì'])->assertSessionHasNoErrors();
        $this->come($this->socio)->get(route('area-soci.segreteria'))->assertNotFound();
        $this->post(route('area-soci.segreteria.store'), ['argomento' => 'altro', 'oggetto' => 'x', 'testo' => 'x'])->assertNotFound();
        $this->get(route('area-soci.dashboard'))->assertOk()->assertDontSee(route('area-soci.segreteria'));

        $this->come($this->admin)->get(route('segreteria.index'))->assertOk()->assertSee('è spento');
        $this->put(route('segreteria.impostazioni'), ['attiva' => '1', 'istruzioni' => 'Rispondiamo il martedì'])->assertRedirect(route('segreteria.index'));
        $this->come($this->socio)->get(route('area-soci.segreteria'))->assertOk()->assertSee('Rispondiamo il martedì');
        $this->get(route('area-soci.dashboard'))->assertSee(route('area-soci.segreteria'));

        // Spento di nuovo: la conversazione già aperta si finisce, una nuova no
        $richiesta = $this->scrive();
        $this->associazione->fresh()->impostazioni(SegreteriaSettings::class)->aggiorna(['attiva' => false]);
        $this->come($this->socio)->get(route('area-soci.segreteria'))->assertOk()->assertSee('Dichiarazione')->assertDontSee('name="argomento"', false);
        $this->post(route('area-soci.segreteria.rispondi', $richiesta->id), ['testo' => 'Ancora io'])->assertSessionHas('success');
        $this->post(route('area-soci.segreteria.store'), ['argomento' => 'altro', 'oggetto' => 'x', 'testo' => 'x'])->assertNotFound();
    }

    public function test_apertura_con_allegato_e_dati_sbagliati(): void
    {
        $this->come($this->socio)->post(route('area-soci.segreteria.store'), ['argomento' => 'inventato', 'oggetto' => '', 'testo' => '', 'file' => UploadedFile::fake()->create('programma.exe', 10)])
            ->assertSessionHasErrors(['argomento', 'oggetto', 'testo', 'file']);
        $this->post(route('area-soci.segreteria.store'), ['argomento' => 'altro', 'oggetto' => 'x', 'testo' => 'x', 'file' => UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf')])->assertSessionHasErrors('file');
        $this->assertSame(0, RichiestaSegreteria::allTenants()->count());

        $richiesta = $this->scrive(['file' => UploadedFile::fake()->create('certificato medico.pdf', 20, 'application/pdf')]);
        $this->assertSame([RichiestaSegreteria::NUOVA, true, false, 'Anna Neri'], [$richiesta->stato, $richiesta->da_rispondere, $richiesta->da_tutore, $richiesta->richiedente]);
        $messaggio = $richiesta->messaggi()->sole();
        $this->assertFalse($messaggio->dalla_segreteria);

        $this->come($this->socio)->get(route('area-soci.segreteria'))->assertSee('certificato medico.pdf')->assertSee('Mi serve una dichiarazione.');
        $this->get(route('area-soci.segreteria.file', $messaggio->id))->assertOk()->assertDownload('certificato medico.pdf');
        $this->come($this->admin)->get(route('segreteria.file', [$richiesta, $messaggio->id]))->assertOk()->assertDownload('certificato medico.pdf');
        // Un messaggio senza file non ha niente da scaricare
        $senza = $this->scrive(['oggetto' => 'Senza file'])->messaggi()->sole();
        $this->come($this->socio)->get(route('area-soci.segreteria.file', $senza->id))->assertNotFound();
    }

    public function test_non_piu_di_cinque_richieste_aperte(): void
    {
        foreach (range(1, RichiesteSegreteria::APERTE) as $i) {
            $ultima = $this->scrive(['oggetto' => "Numero {$i}"]);
        }
        $this->come($this->socio)->post(route('area-soci.segreteria.store'), ['argomento' => 'altro', 'oggetto' => 'Una di troppo', 'testo' => 'x'])->assertSessionHas('warning')->assertSessionMissing('success');
        $this->assertSame(RichiesteSegreteria::APERTE, RichiestaSegreteria::allTenants()->count());

        app(RichiesteSegreteria::class)->chiudi($ultima, true);
        $this->scrive(['oggetto' => 'Ora sì']);
    }

    public function test_risposta_chiusura_e_riapertura(): void
    {
        $richiesta = $this->scrive();
        $this->come($this->admin)->get(route('segreteria.index'))->assertSee('Dichiarazione')->assertSee('Da rispondere')->assertSee('title="Richieste a cui rispondere">1<', false);
        $this->post(route('segreteria.rispondi', $richiesta), ['testo' => ''])->assertSessionHasErrors('testo');
        $this->post(route('segreteria.rispondi', $richiesta), ['testo' => "È pronta.\nPassa in sede.", 'file' => UploadedFile::fake()->create('modulo.pdf', 5, 'application/pdf')])->assertSessionHas('success', 'Risposta inviata: arriva anche per email.');
        $richiesta->refresh();
        $this->assertSame([RichiestaSegreteria::IN_CORSO, false, null], [$richiesta->stato, $richiesta->da_rispondere, $richiesta->chiusa_il]);

        // Chi ha scritto vede la risposta senza il nome di chi l'ha data
        $this->come($this->socio)->get(route('area-soci.segreteria'))->assertSee('Passa in sede.')->assertSee('modulo.pdf')->assertSee('Risposta ricevuta')->assertDontSee($this->admin->cognome);
        Notification::assertSentOnDemand(MessaggioSegreteriaNotification::class, function (MessaggioSegreteriaNotification $n, array $canali, AnonymousNotifiable $a): bool {
            $email = $n->toMail($a);

            return $a->routes['mail'] === 'anna@example.com' && $email->introLines === ['Risposta della segreteria:', 'È pronta.', 'Passa in sede.'] && $email->actionUrl === route('area-soci.segreteria');
        });

        $this->come($this->admin)->post(route('segreteria.rispondi', $richiesta), ['testo' => 'Ciao', 'chiudi' => '1']);
        $this->assertSame(RichiestaSegreteria::CHIUSA, $richiesta->fresh()->stato);
        $this->get(route('segreteria.index'))->assertSee('Nessuna richiesta.');
        $this->get(route('segreteria.index', ['filtro' => 'chiusa']))->assertSee('Dichiarazione');

        $this->come($this->socio)->post(route('area-soci.segreteria.rispondi', $richiesta->id), ['testo' => 'Un\'altra cosa'])->assertSessionHas('success');
        $richiesta->refresh();
        $this->assertSame([RichiestaSegreteria::IN_CORSO, true, null], [$richiesta->stato, $richiesta->da_rispondere, $richiesta->chiusa_il]);
        $this->assertSame(4, $richiesta->messaggi()->count());

        // Chiudere e riaprire senza scrivere
        $this->come($this->admin)->put(route('segreteria.update', $richiesta), ['chiusa' => '1'])->assertSessionHasNoErrors();
        $this->assertNotNull($richiesta->fresh()->chiusa_il);
        $this->put(route('segreteria.update', $richiesta), ['chiusa' => '0']);
        $this->assertSame([RichiestaSegreteria::IN_CORSO, null], [$richiesta->fresh()->stato, $richiesta->fresh()->chiusa_il]);
    }

    public function test_senza_un_indirizzo_che_funziona_lo_dice(): void
    {
        $senza = $this->socio(['email' => null]);
        $richiesta = $this->scrive([], $senza);
        $this->come($this->admin)->post(route('segreteria.rispondi', $richiesta), ['testo' => 'Ecco'])->assertSessionHas('success', 'Risposta salvata. Manca un indirizzo email che funziona: avvisa tu chi ha scritto.');
        $this->assertSame(1, $richiesta->messaggi()->where('dalla_segreteria', true)->count());
        Notification::assertSentOnDemandTimes(MessaggioSegreteriaNotification::class, 0);
    }

    public function test_assegnazione_e_a_chi_arrivano_gli_avvisi(): void
    {
        $segreteria = $this->staff('segretario');
        $tesoriere = $this->staff('tesoriere');
        $spento = $this->staff('segretario', ['attivo' => false]);
        $richiesta = $this->scrive();
        Notification::assertSentTo([$this->admin, $segreteria], MessaggioSegreteriaNotification::class, fn ($n, array $canali, Utente $u): bool => $canali === ['database', 'mail']
            // Il testo del messaggio non esce per email
            && ! str_contains(implode(' ', $n->toMail($u)->introLines), 'Mi serve') && $n->toArray($u)['richiesta_id'] === $n->richiesta->id);
        Notification::assertNotSentTo([$tesoriere, $spento], MessaggioSegreteriaNotification::class);

        foreach ([$tesoriere, $spento] as $chi) {
            $this->come($this->admin)->put(route('segreteria.update', $richiesta), ['assegnata_a' => $chi->id])->assertSessionHasErrors('assegnata_a');
        }
        $this->come($this->admin)->put(route('segreteria.update', $richiesta), ['assegnata_a' => $segreteria->id])->assertSessionHasNoErrors();
        $this->assertSame([$segreteria->id, RichiestaSegreteria::IN_CORSO], [$richiesta->fresh()->assegnata_a, $richiesta->fresh()->stato]);
        Notification::assertSentToTimes($segreteria, MessaggioSegreteriaNotification::class, 2);
        // La stessa persona di nuovo: nessun altro avviso
        $this->put(route('segreteria.update', $richiesta), ['assegnata_a' => $segreteria->id]);
        Notification::assertSentToTimes($segreteria, MessaggioSegreteriaNotification::class, 2);

        // Da qui scrive solo a chi se ne occupa
        $this->come($this->socio)->post(route('area-soci.segreteria.rispondi', $richiesta->id), ['testo' => 'Novità?']);
        Notification::assertSentToTimes($segreteria, MessaggioSegreteriaNotification::class, 3);
        Notification::assertSentToTimes($this->admin, MessaggioSegreteriaNotification::class, 1);
        $this->come($segreteria)->get(route('segreteria.index', ['filtro' => 'mie']))->assertSee('Dichiarazione');
        $this->come($this->admin)->get(route('segreteria.index', ['filtro' => 'mie']))->assertSee('Nessuna richiesta.');

        // Se l'incaricato non può più occuparsene, l'avviso torna a tutti
        $segreteria->syncRoles(['tesoriere']);
        $this->come($this->socio)->post(route('area-soci.segreteria.rispondi', $richiesta->id), ['testo' => 'C\'è qualcuno?']);
        Notification::assertSentToTimes($this->admin, MessaggioSegreteriaNotification::class, 2);
        $this->come($this->admin)->put(route('segreteria.update', $richiesta), ['assegnata_a' => ''])->assertSessionHasNoErrors();
        $this->assertNull($richiesta->fresh()->assegnata_a);
        // Affidarla a sé stessi non manda niente
        $this->put(route('segreteria.update', $richiesta), ['assegnata_a' => $this->admin->id]);
        Notification::assertSentToTimes($this->admin, MessaggioSegreteriaNotification::class, 2);
    }

    public function test_permessi(): void
    {
        $richiesta = $this->scrive();
        foreach (['tesoriere', 'consigliere', 'volontario', 'revisore'] as $ruolo) {
            $this->come($this->staff($ruolo))->get(route('segreteria.index'))->assertForbidden();
            $this->get(route('segreteria.show', $richiesta))->assertForbidden();
            $this->post(route('segreteria.rispondi', $richiesta), ['testo' => 'x'])->assertForbidden();
        }
        // Chi lavora ogni giorno con i soci risponde, ma non cancella
        $operatore = $this->staff('operatore');
        $this->come($operatore)->get(route('segreteria.show', $richiesta))->assertOk()->assertDontSee('Elimina');
        $this->post(route('segreteria.rispondi', $richiesta), ['testo' => 'Eccomi'])->assertSessionHas('success');
        $this->delete(route('segreteria.destroy', $richiesta))->assertForbidden();

        $file = $richiesta->messaggi()->firstOrFail();
        $file->addMedia(UploadedFile::fake()->create('a.pdf', 5))->toMediaCollection(MessaggioSegreteria::COLLEZIONE_ALLEGATI);
        $percorso = $file->allegato()->getPathRelativeToRoot();
        Storage::disk('media_private')->assertExists($percorso);
        $this->come($this->staff('segretario'))->delete(route('segreteria.destroy', $richiesta))->assertRedirect(route('segreteria.index'));
        $this->assertSame([0, 0], [RichiestaSegreteria::allTenants()->count(), MessaggioSegreteria::allTenants()->count()]);
        Storage::disk('media_private')->assertMissing($percorso);
    }

    public function test_chi_segue_una_sede_vede_solo_i_suoi_soci(): void
    {
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $limitato = $this->staff('responsabile_sede');
        $limitato->sedi()->sync([$nord->id]);
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $delNord = $this->scrive(['oggetto' => 'Dal nord'], $this->socio(['sede_id' => $nord->id]));
        Notification::assertSentToTimes($limitato, MessaggioSegreteriaNotification::class, 1);
        $delSud = $this->scrive(['oggetto' => 'Dal sud'], $this->socio(['sede_id' => $sud->id]));
        Notification::assertSentToTimes($limitato, MessaggioSegreteriaNotification::class, 1);

        $this->come($limitato)->get(route('segreteria.index'))->assertSee('Dal nord')->assertDontSee('Dal sud');
        $this->get(route('segreteria.show', $delSud))->assertNotFound();
        $this->post(route('segreteria.rispondi', $delNord), ['testo' => 'Ok'])->assertSessionHas('success');
        $this->put(route('segreteria.impostazioni'), ['attiva' => '0'])->assertForbidden();
        $this->come($this->admin)->put(route('segreteria.update', $delSud), ['assegnata_a' => $limitato->id])->assertSessionHasErrors('assegnata_a');
    }

    public function test_un_altra_associazione_e_un_altro_socio_non_ci_arrivano(): void
    {
        $richiesta = $this->scrive(['file' => UploadedFile::fake()->create('mio.pdf', 5, 'application/pdf')]);
        $messaggio = $richiesta->messaggi()->sole();
        $altro = $this->socio(['nome' => 'Altro']);
        $this->come($altro)->get(route('area-soci.segreteria'))->assertOk()->assertDontSee('Dichiarazione');
        $this->post(route('area-soci.segreteria.rispondi', $richiesta->id), ['testo' => 'x'])->assertNotFound();
        $this->get(route('area-soci.segreteria.file', $messaggio->id))->assertNotFound();

        $estranea = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $estranea->id]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->come($admin)->get(route('segreteria.show', $richiesta))->assertNotFound();
        $this->get(route('segreteria.file', [$richiesta, $messaggio->id]))->assertNotFound();
        $this->put(route('segreteria.update', $richiesta), ['chiusa' => '1'])->assertNotFound();
        // Un messaggio di un'altra richiesta non si raggiunge dall'indirizzo di questa
        $seconda = $this->scrive(['oggetto' => 'Seconda']);
        $this->come($this->admin)->get(route('segreteria.file', [$seconda, $messaggio->id]))->assertNotFound();
        // Chi non è più socio non scrive
        $this->come($this->socio(['stato' => Socio::STATO_RADIATO]))->post(route('area-soci.segreteria.store'), ['argomento' => 'altro', 'oggetto' => 'x', 'testo' => 'x']);
        $this->assertSame(2, RichiestaSegreteria::allTenants()->count());
    }

    public function test_chi_ha_la_tutela_scrive_per_il_minorenne(): void
    {
        [$figlio, $tutore, $tutela] = $this->figlio('mamma@example.com');
        $slug = $this->associazione->slug;
        $this->come($tutore)->get(route('pubblico.account.tutele.segreteria', [$slug, $tutela]))->assertOk()->assertSee('Leo Neri');
        $this->post(route('pubblico.account.tutele.segreteria.store', [$slug, $tutela]), ['argomento' => 'attivita', 'oggetto' => 'Allenamenti', 'testo' => 'Da lunedì non viene'])->assertSessionHas('success');
        $richiesta = RichiestaSegreteria::allTenants()->sole();
        $this->assertSame([true, $tutore->id, $figlio->id], [$richiesta->da_tutore, $richiesta->account_id, $richiesta->socio_id]);
        $this->assertStringContainsString('(per Leo Neri)', $richiesta->richiedente);

        // Il minorenne e un secondo tutore non la leggono
        $this->come($figlio)->get(route('area-soci.segreteria'))->assertDontSee('Allenamenti');
        $this->post(route('area-soci.segreteria.rispondi', $richiesta->id), ['testo' => 'x'])->assertNotFound();
        $papa = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'papa@example.com']);
        $sua = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $papa->id, 'socio_id' => $figlio->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        $this->come($papa)->get(route('pubblico.account.tutele.segreteria', [$slug, $sua]))->assertOk()->assertDontSee('Allenamenti');

        $this->come($this->admin)->post(route('segreteria.rispondi', $richiesta), ['testo' => 'Va bene'])->assertSessionHas('success');
        $this->assertSame(1, $this->avvisati('mamma@example.com'));
        $this->assertSame(route('pubblico.account.tutele.segreteria', [$slug, $tutela]), (new MessaggioSegreteriaNotification($richiesta, 'x'))->toMail(new AnonymousNotifiable)->actionUrl);

        // Revocata la tutela, la risposta non parte più
        $tutela->update(['revocata_at' => now()]);
        $this->come($tutore)->get(route('pubblico.account.tutele.segreteria', [$slug, $tutela]))->assertNotFound();
        $this->come($this->admin)->post(route('segreteria.rispondi', $richiesta), ['testo' => 'Altro'])->assertSessionHas('success', 'Risposta salvata. Manca un indirizzo email che funziona: avvisa tu chi ha scritto.');
        $this->assertSame([1, 0], [$this->avvisati('mamma@example.com'), $this->avvisati('leo@example.com')]);
    }

    public function test_dall_account_del_sito_la_risposta_va_a_quell_account(): void
    {
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'anna.sito@example.com', 'socio_id' => $this->socio->id]);
        $slug = $this->associazione->slug;
        $this->come($account)->get(route('pubblico.account.segreteria', $slug))->assertOk()->assertSee('Scrivi alla segreteria');
        $this->post(route('pubblico.account.segreteria.store', $slug), ['argomento' => 'quota', 'oggetto' => 'Quota', 'testo' => 'Quanto devo?'])->assertSessionHas('success');
        $richiesta = RichiestaSegreteria::allTenants()->sole();
        $this->assertSame(route('pubblico.account.segreteria', $slug), (new MessaggioSegreteriaNotification($richiesta, 'x'))->toMail(new AnonymousNotifiable)->actionUrl);
        // È sua anche nell'area soci
        $this->come($this->socio)->get(route('area-soci.segreteria'))->assertSee('Quanto devo?');

        $servizio = app(RichiesteSegreteria::class);
        $servizio->rispondi($richiesta, $this->admin, 'Venti euro', null, false);
        $this->assertSame([1, 0], [$this->avvisati('anna.sito@example.com'), $this->avvisati('anna@example.com')]);
        // Email cambiata e non confermata: si usa quella della scheda
        $account->forceFill(['email_verified_at' => null])->save();
        $servizio->rispondi($richiesta, $this->admin, 'Venti euro', null, false);
        $this->assertSame([1, 1], [$this->avvisati('anna.sito@example.com'), $this->avvisati('anna@example.com')]);
    }

    public function test_conservazione_solo_quelle_chiuse_da_tempo(): void
    {
        $vecchia = $this->scrive(['oggetto' => 'Vecchia', 'file' => UploadedFile::fake()->create('v.pdf', 5, 'application/pdf')]);
        $percorso = $vecchia->messaggi()->sole()->allegato()->getPathRelativeToRoot();
        $aperta = $this->scrive(['oggetto' => 'Ancora aperta']);
        app(RichiesteSegreteria::class)->chiudi($vecchia, true);
        $this->travel(7)->months();
        $recente = $this->scrive(['oggetto' => 'Recente']);
        app(RichiesteSegreteria::class)->chiudi($recente, true);

        $conservazione = app(Conservazione::class);
        $this->assertArrayNotHasKey('richieste_segreteria', $conservazione->anteprima($this->associazione->id));
        RegolaConservazione::allTenants()->create(['associazione_id' => $this->associazione->id, 'categoria' => 'richieste_segreteria', 'mesi' => 6]);
        $anteprima = $conservazione->anteprima($this->associazione->id);
        $this->assertSame([$vecchia->id], array_column($anteprima['richieste_segreteria']['righe'], 'id'));
        // L'oggetto può essere delicato: non è nell'anteprima
        $this->assertStringNotContainsString('Vecchia', (string) json_encode($anteprima));
        $this->assertSame(1, $conservazione->applica($this->associazione->id, $anteprima)['richieste_segreteria']);
        $this->assertEqualsCanonicalizing([$aperta->id, $recente->id], RichiestaSegreteria::allTenants()->pluck('id')->all());
        Storage::disk('media_private')->assertMissing($percorso);
    }

    public function test_archivio_dei_dati_personali(): void
    {
        $richiesta = $this->scrive(['file' => UploadedFile::fake()->create('certificato.pdf', 5, 'application/pdf')]);
        app(RichiesteSegreteria::class)->rispondi($richiesta, $this->admin, 'Ricevuto', null, false);
        $voce = app(DatiPersonali::class)->socio($this->socio)['richieste_alla_segreteria'][0];
        $this->assertSame(['Anna Neri', 'Segreteria'], array_column($voce['messaggi'], 'autore'));
        [$percorso, $cartella] = app(ArchivioDatiPersonali::class)->creaOra($this->socio);
        $zip = new ZipArchive;
        $zip->open($percorso);
        $this->assertNotFalse($zip->locateName($voce['messaggi'][0]['file_nell_archivio']));
        $zip->close();
        $cartella->delete();

        // Quello che scrive chi ha la tutela è nei suoi dati, non in quelli del minorenne
        [$figlio, $tutore, $tutela] = $this->figlio('mamma@example.com');
        $this->come($tutore)->post(route('pubblico.account.tutele.segreteria.store', [$this->associazione->slug, $tutela]), ['argomento' => 'altro', 'oggetto' => 'Riservato', 'testo' => 'Una cosa in famiglia']);
        $delFiglio = app(DatiPersonali::class)->socio($figlio)['richieste_alla_segreteria'];
        $this->assertCount(1, $delFiglio);
        $this->assertStringNotContainsString('Riservato', (string) json_encode($delFiglio));
        $this->assertStringContainsString('Una cosa in famiglia', (string) json_encode(app(DatiPersonali::class)->account($tutore)['richieste_alla_segreteria']));
    }

    public function test_chi_ha_la_tutela_chiude_il_suo_account(): void
    {
        [, $tutore, $tutela] = $this->figlio('mamma@example.com');
        $this->come($tutore)->post(route('pubblico.account.tutele.segreteria.store', [$this->associazione->slug, $tutela]), ['argomento' => 'altro', 'oggetto' => 'Riservato', 'testo' => 'Una cosa in famiglia', 'file' => UploadedFile::fake()->create('f.pdf', 5, 'application/pdf')])->assertSessionHas('success');
        $percorso = MessaggioSegreteria::allTenants()->sole()->allegato()->getPathRelativeToRoot();
        // La richiesta del socio adulto resta: è della sua scheda
        $delSocio = $this->scrive();

        $tutore->fresh()->anonimizza();
        $this->assertSame([$delSocio->id], RichiestaSegreteria::allTenants()->pluck('id')->all());
        $this->assertSame(1, MessaggioSegreteria::allTenants()->count());
        Storage::disk('media_private')->assertMissing($percorso);
    }

    public function test_scheda_ridotta_e_schede_doppie(): void
    {
        $doppia = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri bis']);
        $richiesta = $this->scrive([], $doppia);
        app(MergeSociService::class)->merge($this->socio, $doppia);
        $this->assertSame($this->socio->id, $richiesta->fresh()->socio_id);

        app(AnonimizzaSocio::class)->riduci($this->socio->fresh());
        $this->assertSame([0, 0], [RichiestaSegreteria::allTenants()->count(), MessaggioSegreteria::allTenants()->count()]);
    }
}
