<?php

namespace Tests\Feature\VolontariTurni;

use App\Models\Associazione;
use App\Models\CandidaturaVolontario;
use App\Models\Mansione;
use App\Models\RegolaConservazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Notifications\VolontariTurni\CandidaturaVolontarioNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Settings\ModuliSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/** «Diventa volontario»: posizioni sul sito, candidature, accoglienza e cancellazione. */
class PosizioniVolontariatoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private const PERSONA = ['nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'Anna.Rossi@example.com', 'data_nascita' => '1990-05-04', 'messaggio' => 'Il sabato sono libera', 'privacy' => '1'];

    private const RISPOSTA = 'Grazie! Abbiamo ricevuto la tua candidatura: ti contatteremo noi.';

    private const REGISTRO = ['registro' => '1', 'sezione' => 'stabile', 'nato_a' => 'Roma', 'residenza' => 'Via Roma 1, Roma', 'iniziato_il' => '2027-03-21'];

    private Mansione $posizione;

    private string $sito;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-20 09:00:00');
        config(['honeypot.enabled' => false]);
        Notification::fake();
        $this->configuraTenant();
        // Nomi fissi: quelli casuali possono contenere il cognome che si cerca
        $this->associazione->update(['nome' => 'Circolo di prova', 'frontend_pubblico_attivo' => true]);
        $this->admin->update(['nome' => 'Ivo', 'cognome' => 'Bianchi']);
        $this->posizione = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Doposcuola', 'pubblica' => true, 'impegno' => 'Due ore a settimana', 'cosa_serve' => 'Pazienza']);
        $this->sito = "/a/{$this->associazione->slug}/volontariato";
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function candida(array $dati = [], ?Mansione $posizione = null): TestResponse
    {
        return $this->post($this->sito.'/'.($posizione ?? $this->posizione)->id, $dati + self::PERSONA);
    }

    /** @param  array<string, mixed>  $dati */
    private function candidatura(array $dati = []): CandidaturaVolontario
    {
        return CandidaturaVolontario::create($dati + ['associazione_id' => $this->associazione->id, 'mansione_id' => $this->posizione->id, 'posizione' => 'Doposcuola', 'nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'anna.rossi@example.com', 'data_nascita' => '1990-05-04']);
    }

    /** @param  array<string, mixed>  $dati */
    private function accogli(CandidaturaVolontario $candidatura, array $dati = ['scheda' => '1']): TestResponse
    {
        return $this->post("/volontari/candidature/{$candidatura->id}/accogli", $dati);
    }

    public function test_sul_sito_ci_sono_solo_le_posizioni_pubbliche(): void
    {
        $interna = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cassa interna']);
        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $altrui = Mansione::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Posizione altrui', 'pubblica' => true]);

        $this->get($this->sito)->assertOk()->assertSee('Doposcuola')->assertSee('Due ore a settimana')->assertSee('Pazienza')->assertDontSee('Cassa interna')->assertDontSee('Posizione altrui');
        $this->get("{$this->sito}/{$this->posizione->id}")->assertOk()->assertSee('Non scrivere notizie sulla salute');
        foreach ([$interna, $altrui] as $mansione) {
            $this->get("{$this->sito}/{$mansione->id}")->assertNotFound();
            $this->candida([], $mansione)->assertNotFound();
        }
        $this->get("/a/{$this->associazione->slug}")->assertSee('Diventa volontario');
        $this->get("/a/{$this->associazione->slug}/sitemap.xml")->assertSee($this->sito);

        // Senza posizioni aperte la pagina non c'è e il sito non la nomina
        $this->posizione->update(['pubblica' => false]);
        $this->get($this->sito)->assertNotFound();
        $this->get("/a/{$this->associazione->slug}")->assertDontSee('Diventa volontario');
        $this->get("/a/{$this->associazione->slug}/sitemap.xml")->assertDontSee($this->sito);
        $this->assertSame(0, CandidaturaVolontario::withoutGlobalScopes()->count());
    }

    public function test_chi_si_candida_arriva_all_ufficio_una_volta_sola(): void
    {
        $this->candida()->assertRedirect($this->sito)->assertSessionHas('success', self::RISPOSTA);
        $this->candida(['email' => 'ANNA.rossi@example.com', 'nome' => 'anna '])->assertRedirect($this->sito)->assertSessionHas('success', self::RISPOSTA);

        $candidatura = CandidaturaVolontario::sole();
        $this->assertSame(['nuova', 'Doposcuola', 'anna.rossi@example.com', $this->associazione->id], [$candidatura->stato, $candidatura->posizione, $candidatura->email, $candidatura->associazione_id]);
        Notification::assertSentToTimes($this->admin, CandidaturaVolontarioNotification::class, 1);
        // L'avviso non porta in giro i dati della persona
        $avviso = (string) (new CandidaturaVolontarioNotification($candidatura))->toMail($this->admin)->render();
        $this->assertStringContainsString('Doposcuola', $avviso);
        $this->assertStringNotContainsString('Rossi', $avviso);

        // Un fratello con l'email dello stesso genitore è un'altra persona
        $this->candida(['nome' => 'Bruno']);
        $this->assertSame(2, CandidaturaVolontario::count());
        // Chiusa la prima, la stessa persona può riprovare
        $candidatura->update(['stato' => CandidaturaVolontario::RIFIUTATA, 'decisa_il' => now()]);
        $this->candida();
        $this->assertSame(3, CandidaturaVolontario::count());
    }

    public function test_la_risposta_non_dice_se_la_persona_e_gia_socia(): void
    {
        $this->creaSocio(['nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'anna.rossi@example.com']);
        $this->candida()->assertRedirect($this->sito)->assertSessionHas('success', self::RISPOSTA)->assertSessionHasNoErrors();
    }

    public function test_per_un_minorenne_serve_il_tutore(): void
    {
        $this->candida(['data_nascita' => '2012-01-01'])->assertSessionHasErrors(['tutore_nome', 'tutore_telefono', 'tutore_email']);
        $tutore = ['tutore_nome' => 'Ada Rossi', 'tutore_telefono' => '3331234567', 'tutore_email' => 'ada@example.com'];
        $this->candida(['data_nascita' => '2012-01-01'] + $tutore)->assertSessionHasNoErrors();
        $this->assertSame('Ada Rossi', CandidaturaVolontario::sole()->tutore_nome);

        // I dati di un tutore per un maggiorenne non si raccolgono
        $this->candida(['nome' => 'Carla'] + $tutore)->assertSessionHasNoErrors();
        $this->assertNull(CandidaturaVolontario::where('nome', 'Carla')->sole()->tutore_nome);
    }

    public function test_dati_non_validi_robot_e_troppi_invii(): void
    {
        $this->candida(['privacy' => null, 'email' => 'non-valida', 'data_nascita' => '2030-01-01', 'cognome' => ''])->assertSessionHasErrors(['privacy', 'email', 'data_nascita', 'cognome']);
        // Il campo nascosto lo riempie solo un robot: vede un finto successo e non resta niente
        config(['honeypot.enabled' => true, 'honeypot.randomize_name_field_name' => false, 'honeypot.valid_from_timestamp' => false]);
        $this->candida(['website_url' => 'http://spam.example.com'])->assertSessionHas('success');
        $this->assertSame(0, CandidaturaVolontario::count());

        config(['honeypot.enabled' => false]);
        for ($i = 0; $i < 6; $i++) {
            $ultima = $this->candida(['nome' => 'Persona '.$i]);
        }
        $ultima->assertTooManyRequests();
        $this->assertLessThan(6, CandidaturaVolontario::count());
    }

    #[DataProvider('lingue')]
    public function test_il_sito_in_un_altra_lingua(string $lingua, string $titolo, string $bottone): void
    {
        $this->associazione->impostazioni(ModuliSettings::class)->aggiorna(['lingue' => [$lingua]]);
        $this->get($this->sito.'?lang='.$lingua)->assertOk()->assertSee($titolo)->assertDontSee('Diventa volontario');
        $this->get("{$this->sito}/{$this->posizione->id}")->assertOk()->assertSee($bottone)->assertDontSee('Invia la candidatura');
    }

    /** @return array<string, list<string>> */
    public static function lingue(): array
    {
        return ['inglese' => ['en', 'Become a volunteer', 'Send the application'], 'tedesco' => ['de', 'Freiwillig mitmachen', 'Bewerbung senden'],
            'spagnolo' => ['es', 'Hazte voluntario', 'Enviar la candidatura'], 'francese' => ['fr', 'Devenir bénévole', 'Envoyer la candidature']];
    }

    public function test_mettere_una_posizione_sul_sito_crea_la_regola_di_conservazione_una_volta(): void
    {
        $this->come($this->admin);
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Casa delle associazioni']);
        $mansione = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Autista']);
        $this->assertFalse($mansione->refresh()->pubblica);

        $this->put("/mansioni/{$mansione->id}/sito", ['impegno' => 'Una volta al mese'])->assertRedirect('/mansioni');
        $this->assertSame(0, RegolaConservazione::count());
        $this->put("/mansioni/{$mansione->id}/sito", ['pubblica' => '1', 'impegno' => 'Una volta al mese', 'cosa_serve' => 'Patente B', 'sede_id' => $sede->id])->assertRedirect('/mansioni');
        $this->assertSame(6, RegolaConservazione::where('categoria', 'candidature_volontari')->sole()->mesi);
        $this->get('/mansioni')->assertOk()->assertSee('Sul sito');
        $this->get($this->sito)->assertSee('Casa delle associazioni')->assertSee('Patente B');
        $this->get("{$this->sito}/{$mansione->id}")->assertSee('dopo 6 mesi dalla decisione');

        // Modificare il nome non tocca la posizione, e una regola tolta non torna da sola
        $this->put("/mansioni/{$mansione->id}", ['nome' => 'Autista del pulmino']);
        $this->assertTrue($mansione->refresh()->pubblica);
        RegolaConservazione::query()->delete();
        $this->put("/mansioni/{$mansione->id}/sito", ['pubblica' => '1']);
        $this->assertSame(0, RegolaConservazione::count());
        $this->get("{$this->sito}/{$mansione->id}")->assertDontSee('mesi dalla decisione');

        $altra = Associazione::factory()->create();
        $sedeAltrui = Sede::create(['associazione_id' => $altra->id, 'nome' => 'Altrove']);
        $this->put("/mansioni/{$mansione->id}/sito", ['pubblica' => '1', 'sede_id' => $sedeAltrui->id])->assertSessionHasErrors('sede_id');
    }

    public function test_accolta_diventa_scheda_e_iscrizione_nel_registro(): void
    {
        $this->come($this->admin);
        $candidatura = $this->candidatura(['telefono' => '3331234567']);
        $this->get('/volontari/candidature')->assertOk()->assertSee('Anna Rossi');
        $this->get("/volontari/candidature/{$candidatura->id}")->assertOk()->assertSee('Crea la scheda socio');
        $this->put("/volontari/candidature/{$candidatura->id}", ['stato' => 'colloquio', 'note' => 'Sentita al telefono'])->assertSessionHasNoErrors();
        $this->assertSame(['colloquio', null], [$candidatura->refresh()->stato, $candidatura->decisa_il]);

        // Il registro vuole i suoi dati: senza, non succede niente
        $this->accogli($candidatura, ['scheda' => '1', 'registro' => '1', 'sezione' => 'stabile'])->assertSessionHasErrors(['residenza', 'iniziato_il']);
        $this->accogli($candidatura, [])->assertSessionHasErrors('candidatura');
        $this->assertSame(0, Socio::count());

        $this->accogli($candidatura, ['scheda' => '1'] + self::REGISTRO)->assertSessionHasNoErrors();
        $socio = Socio::sole();
        $this->assertSame(['Anna', 'Rossi', 'anna.rossi@example.com', '3331234567', '1990-05-04', Socio::STATO_IN_ATTESA, true],
            [$socio->nome, $socio->cognome, $socio->email, $socio->telefono, $socio->data_nascita->toDateString(), $socio->stato, $socio->volontario_attivo]);
        $this->assertSame([$this->posizione->id], $socio->mansioni()->pluck('mansioni.id')->all());
        $this->assertSame(0, Tessera::count());
        $iscrizione = VolontarioRegistro::sole();
        $this->assertSame([$socio->id, 1, 'Rossi', '1990-05-04'], [$iscrizione->socio_id, $iscrizione->numero, $iscrizione->cognome, $iscrizione->nato_il->toDateString()]);
        $this->assertSame(['accolta', $socio->id], [$candidatura->refresh()->stato, $candidatura->socio_id]);
        $this->assertNotNull($candidatura->decisa_il);

        // Un secondo clic, un rifiuto dopo: niente di doppio
        $this->accogli($candidatura, ['scheda' => '1'] + self::REGISTRO)->assertSessionHasErrors('candidatura');
        $this->put("/volontari/candidature/{$candidatura->id}", ['stato' => 'rifiutata'])->assertSessionHasErrors('candidatura');
        $this->assertSame([1, 1, 'accolta'], [Socio::count(), VolontarioRegistro::count(), $candidatura->refresh()->stato]);
        $this->get("/volontari/candidature/{$candidatura->id}")->assertOk()->assertSee('Anna Rossi, n.')->assertDontSee('Accogli la candidatura');

        // La stessa persona per un'altra posizione: stessa scheda, stessa iscrizione
        $cucina = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cucina']);
        $seconda = $this->candidatura(['mansione_id' => $cucina->id, 'posizione' => 'Cucina', 'email' => 'altra@example.com']);
        $this->get("/volontari/candidature/{$seconda->id}")->assertSee('Collega alla scheda che esiste già')->assertSee('È già nel registro dei volontari, n. 1');
        $this->accogli($seconda, ['scheda' => '1'] + self::REGISTRO)->assertSessionHasNoErrors();
        $this->assertSame([1, 1, 2], [Socio::count(), VolontarioRegistro::count(), $socio->mansioni()->count()]);
        $this->assertSame('anna.rossi@example.com', $socio->refresh()->email);
    }

    public function test_solo_nel_registro_senza_scheda_socio(): void
    {
        $this->come($this->admin);
        $this->accogli($this->candidatura(), ['scheda' => '0'] + self::REGISTRO)->assertSessionHasNoErrors();
        $this->assertSame(0, Socio::count());
        $this->assertSame([null, 'Anna'], [VolontarioRegistro::sole()->socio_id, VolontarioRegistro::sole()->nome]);
    }

    public function test_un_volontario_gia_iscritto_senza_scheda_non_finisce_due_volte_nel_registro(): void
    {
        $this->come($this->admin);
        $this->accogli($this->candidatura(), ['scheda' => '0'] + self::REGISTRO)->assertSessionHasNoErrors();
        $iscrizione = VolontarioRegistro::sole();

        $seconda = $this->candidatura(['posizione' => 'Cucina', 'email' => 'altra@example.com']);
        $this->get("/volontari/candidature/{$seconda->id}")->assertOk()->assertSee('È già nel registro dei volontari, n. 1')->assertDontSee('Iscrivi nel registro dei volontari');
        // Si accoglie senza scegliere altro, e una pagina rimasta aperta non aggiunge una riga
        $this->accogli($seconda, ['scheda' => '0'])->assertSessionHasNoErrors();
        $this->accogli($this->candidatura(['email' => 'terza@example.com']), ['scheda' => '0'] + self::REGISTRO)->assertSessionHasNoErrors();
        $this->assertSame([1, 0, 'accolta'], [VolontarioRegistro::count(), Socio::count(), $seconda->refresh()->stato]);

        // Nel registro c'è solo il codice fiscale: la data di nascita è lì dentro
        $iscrizione->update(['nato_il' => null, 'nato_a' => null, 'codice_fiscale' => 'RSSNNA90E44H501E']);
        $this->accogli($this->candidatura(['email' => 'quarta@example.com']), ['scheda' => '1'])->assertSessionHasNoErrors();
        // Nome e data li ha scritti chi si candida: la riga del registro non si lega da sola alla scheda nuova
        $this->assertSame([1, 1, null], [Socio::count(), VolontarioRegistro::count(), $iscrizione->refresh()->socio_id]);

        // Un'altra persona con lo stesso nome, e chi ha smesso, si iscrivono
        $this->accogli($this->candidatura(['email' => 'omonima@example.com', 'data_nascita' => '1970-01-01']), ['scheda' => '0'] + self::REGISTRO)->assertSessionHasNoErrors();
        $this->assertSame(2, VolontarioRegistro::count());
        VolontarioRegistro::query()->update(['cessato_il' => '2027-01-31']);
        $this->accogli($this->candidatura(['email' => 'torna@example.com']), ['scheda' => '0'] + self::REGISTRO)->assertSessionHasNoErrors();
        $this->assertSame(3, VolontarioRegistro::count());
    }

    public function test_l_email_del_genitore_non_collega_il_figlio_alla_sua_scheda(): void
    {
        $this->come($this->admin);
        $madre = $this->creaSocio(['nome' => 'Ada', 'cognome' => 'Rossi', 'email' => 'casa@example.com', 'data_nascita' => '1980-01-01']);
        $this->accogli($this->candidatura(['nome' => 'Luca', 'email' => 'casa@example.com', 'data_nascita' => '2012-01-01', 'tutore_nome' => 'Ada Rossi', 'tutore_telefono' => '3331234567', 'tutore_email' => 'casa@example.com']))->assertSessionHasNoErrors();

        $figlio = Socio::where('nome', 'Luca')->sole();
        $this->assertSame([null, 'casa@example.com'], [$figlio->email, $figlio->tutore_email]);
        $this->assertFalse((bool) $madre->refresh()->volontario_attivo);
    }

    public function test_una_scheda_cessata_o_nel_cestino_ferma_l_accoglienza(): void
    {
        $this->come($this->admin);
        $socio = $this->creaSocio(['nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'anna.rossi@example.com']);
        $candidatura = $this->candidatura();
        $socio->update(['stato' => Socio::STATO_RADIATO]);
        $this->accogli($candidatura)->assertSessionHasErrors('candidatura');
        $socio->update(['stato' => Socio::STATO_ATTIVO]);
        $socio->delete();
        $this->get("/volontari/candidature/{$candidatura->id}")->assertOk()->assertSee('Esiste già una scheda')->assertDontSee('n. '.$socio->numero_socio);
        $this->accogli($candidatura)->assertSessionHasErrors('candidatura');
        $this->assertSame([1, 'nuova'], [Socio::withTrashed()->count(), $candidatura->refresh()->stato]);

        $socio->restore();
        $this->accogli($candidatura)->assertSessionHasNoErrors();
        $this->assertTrue($socio->refresh()->volontario_attivo);
        $this->assertSame(Socio::STATO_ATTIVO, $socio->stato);
    }

    public function test_i_dati_di_una_scheda_che_non_si_puo_aprire_non_tornano_nel_modulo(): void
    {
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $socio = $this->creaSocio(['nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'anna.rossi@example.com', 'sede_id' => $sud->id, 'luogo_nascita' => 'Matera', 'indirizzo' => 'Via Segreta 1']);
        $candidatura = $this->candidatura(['sede_id' => $nord->id]);
        // Manca la data di inizio: il modulo si riapre con ciò che è stato scritto
        $incompleto = ['scheda' => '1', 'registro' => '1', 'sezione' => 'stabile'];

        // Il registro è di tutta l'associazione: chi vede una sede sola si ferma prima
        $responsabile = tap(Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => Utente::RUOLO_OPERATORE]), fn (Utente $u) => $u->syncRoles(['responsabile_sede']));
        $responsabile->assegnaSedi([$nord->id]);
        $this->come($responsabile);
        $this->accogli($candidatura, $incompleto)->assertForbidden();
        $this->assertNull(session()->getOldInput('nato_a'));

        // Neanche quelli di una scheda nel cestino
        $this->come($this->admin);
        $socio->delete();
        $this->accogli($candidatura, $incompleto)->assertSessionHasErrors('candidatura');
        $this->assertNull(session()->getOldInput('nato_a'));
        $this->assertNull(session()->getOldInput('residenza'));

        // Chi può aprire la scheda li ritrova già scritti
        $socio->restore();
        $this->accogli($candidatura, $incompleto)->assertSessionHasErrors('iniziato_il');
        $this->assertSame('Matera', session()->getOldInput('nato_a'));
        $this->assertSame('nuova', $candidatura->refresh()->stato);
    }

    public function test_permessi_sedi_e_altre_associazioni(): void
    {
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $mia = $this->candidatura(['sede_id' => $nord->id, 'cognome' => 'Delnord']);
        $altraSede = $this->candidatura(['sede_id' => $sud->id, 'cognome' => 'Delsud']);
        $generale = $this->candidatura(['cognome' => 'Ditutti']);
        $crea = fn (string $ruolo) => tap(Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => Utente::RUOLO_OPERATORE]), fn (Utente $u) => $u->syncRoles([$ruolo]));

        // Chi vede solo i turni non legge i recapiti
        $this->come($crea('volontario'));
        $this->get('/volontari/candidature')->assertForbidden();
        $this->get("/volontari/candidature/{$mia->id}")->assertForbidden();
        $this->accogli($mia)->assertForbidden();
        $this->put("/mansioni/{$this->posizione->id}/sito", ['pubblica' => '0'])->assertForbidden();
        $this->delete("/volontari/candidature/{$mia->id}")->assertForbidden();

        // Il responsabile di una sede vede le sue, non le altre né quelle generali
        $responsabile = $crea('responsabile_sede');
        $responsabile->assegnaSedi([$nord->id]);
        $this->come($responsabile);
        $this->get('/volontari/candidature')->assertOk()->assertSee('Delnord')->assertDontSee('Delsud')->assertDontSee('Ditutti');
        $this->get("/volontari/candidature/{$altraSede->id}")->assertNotFound();
        $this->accogli($generale)->assertNotFound();
        $this->put("/mansioni/{$this->posizione->id}/sito", ['pubblica' => '0', 'sede_id' => $nord->id])->assertForbidden();
        // Nome e descrizione sono sul sito: neanche quelli, e non la elimina
        $this->put("/mansioni/{$this->posizione->id}", ['nome' => 'Altro'])->assertForbidden();
        $this->delete("/mansioni/{$this->posizione->id}")->assertForbidden();
        $this->get('/mansioni')->assertOk()->assertSee('Doposcuola')->assertDontSee("/mansioni/{$this->posizione->id}");
        $dellaSede = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cucina', 'pubblica' => true, 'sede_id' => $nord->id]);
        $this->put("/mansioni/{$dellaSede->id}", ['nome' => 'Cucina del Nord'])->assertSessionHasNoErrors();
        $this->assertSame(['Cucina del Nord', 'Doposcuola'], [$dellaSede->refresh()->nome, $this->posizione->refresh()->nome]);
        $this->accogli($mia)->assertSessionHasNoErrors();
        $this->assertSame($nord->id, Socio::sole()->sede_id);
        // Il registro è di tutta l'associazione
        $altraMia = $this->candidatura(['sede_id' => $nord->id, 'nome' => 'Carla', 'email' => 'carla@example.com', 'data_nascita' => '1991-01-01']);
        $this->accogli($altraMia, ['scheda' => '0'] + self::REGISTRO)->assertForbidden();
        $this->assertSame('nuova', $altraMia->refresh()->stato);
        // Chi non legge il registro non scopre da qui che cosa c'è
        VolontarioRegistro::create(['associazione_id' => $this->associazione->id, 'numero' => 7, 'nome' => 'Carla', 'cognome' => 'Rossi', 'nato_il' => '1991-01-01', 'residenza' => 'Roma', 'iniziato_il' => '2027-01-01']);
        $this->get("/volontari/candidature/{$altraMia->id}")->assertOk()->assertDontSee('nel registro dei volontari');
        $this->accogli($altraMia, ['scheda' => '0'] + self::REGISTRO)->assertForbidden();
        $this->accogli($altraMia, ['scheda' => '0'])->assertSessionHasErrors('candidatura');

        $altra = Associazione::factory()->create();
        $this->come(tap(Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]), fn (Utente $u) => $u->syncRoles(['admin_associazione'])));
        $this->get('/volontari/candidature')->assertOk()->assertDontSee('Ditutti');
        $this->get("/volontari/candidature/{$generale->id}")->assertNotFound();
        $this->accogli($generale)->assertNotFound();
        $this->put("/mansioni/{$this->posizione->id}/sito", ['pubblica' => '0'])->assertNotFound();
        // Entrato altrove, sul sito vede e usa comunque la pagina di questa associazione
        $this->candida(['nome' => 'Dario'])->assertSessionHas('success', self::RISPOSTA);
        $this->assertSame($this->associazione->id, CandidaturaVolontario::withoutGlobalScopes()->where('nome', 'Dario')->sole()->associazione_id);
    }

    public function test_dopo_i_mesi_scelti_le_chiuse_si_cancellano_del_tutto(): void
    {
        $this->come($this->admin);
        $this->post('/registri-privacy/conservazione', ['mesi' => ['candidature_volontari' => 5]])->assertSessionHasErrors('mesi.candidature_volontari');
        $this->post('/registri-privacy/conservazione', ['mesi' => ['soci_cessati' => 6]])->assertSessionHasErrors('mesi.soci_cessati');
        RegolaConservazione::create(['associazione_id' => $this->associazione->id, 'categoria' => 'candidature_volontari', 'mesi' => 6]);
        $aperta = $this->candidatura();
        $rifiutata = $this->candidatura(['cognome' => 'Verdi']);
        $this->put("/volontari/candidature/{$rifiutata->id}", ['stato' => 'rifiutata', 'note' => 'Non disponibile'])->assertSessionHasNoErrors();

        $servizio = app(Conservazione::class);
        Carbon::setTestNow('2027-09-20 09:00:00');
        $this->assertSame(0, $servizio->anteprima($this->associazione->id)['candidature_volontari']['totale']);
        Carbon::setTestNow('2027-09-22 09:00:00');
        $anteprima = $servizio->anteprima($this->associazione->id);
        $this->assertSame(['nome' => 'Anna Verdi', 'dettaglio' => 'rifiutata il 20/03/2027'], array_slice($anteprima['candidature_volontari']['righe'][0], 1));
        $this->assertSame(1, $servizio->applica($this->associazione->id, $anteprima)['candidature_volontari']);
        $this->assertSame([$aperta->id], CandidaturaVolontario::pluck('id')->all());
        // Nemmeno il registro delle modifiche ricorda la persona
        $registro = DB::table('activity_log')->where('subject_id', $rifiutata->id)->get()->toJson();
        $this->assertStringNotContainsString('Verdi', $registro);
        $this->assertStringNotContainsString('anna.rossi@example.com', $registro);
    }

    public function test_dati_personali_unione_e_riduzione(): void
    {
        $this->come($this->admin);
        $principale = $this->creaSocio();
        $doppio = $this->creaSocio();
        $candidatura = $this->candidatura(['socio_id' => $doppio->id, 'stato' => CandidaturaVolontario::ACCOLTA, 'decisa_il' => now(), 'messaggio' => 'Il sabato sono libera']);

        app(MergeSociService::class)->merge($principale, $doppio);
        $this->assertSame($principale->id, $candidatura->refresh()->socio_id);
        $this->assertStringContainsString('Il sabato sono libera', (string) json_encode(app(DatiPersonali::class)->socio($principale->refresh())['candidature_volontari']));

        app(AnonimizzaSocio::class)->riduci($principale);
        $this->assertNull($candidatura->fresh());
    }

    public function test_l_ufficio_elimina_una_candidatura(): void
    {
        $this->come($this->admin);
        $candidatura = $this->candidatura();
        $this->delete("/volontari/candidature/{$candidatura->id}")->assertRedirect('/volontari/candidature');
        $this->assertSame(0, CandidaturaVolontario::count());
    }
}
