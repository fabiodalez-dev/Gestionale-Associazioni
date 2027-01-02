<?php

namespace Tests\Feature\Auth;

use App\Mail\Struttura\InvitoAmministratoreMail;
use App\Models\Associazione;
use App\Models\SessioneStaff;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Accesso\AccessoGoogle;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\InvitoStaff;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SoloSso;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ViewErrorBag;
use Mockery\MockInterface;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CodiceDiVerificaFinto;
use Tests\TestCase;

/** «Solo SSO» (#306): il pannello si apre solo con Google o con il provider OpenID Connect. */
class SoloSsoTest extends TestCase
{
    use CodiceDiVerificaFinto, EnvDiProva, ProviderOidcFinto, RefreshDatabase;

    private Associazione $associazione;

    private Utente $utente;

    private Utente $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        Mail::fake();
        $this->accendiOidc();
        $this->associazione = Associazione::factory()->create();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'email' => 'ada@faro.it']);
        $this->super = Utente::factory()->superAdmin()->create(['email' => 'super@faro.it']);
        config(['sicurezza.solo_sso' => true]);
    }

    private function entraConSso(Utente $utente): void
    {
        if ($utente->fresh()->oidc_sub === null) {
            app(AccessoOidc::class)->collega($utente, self::SUB, '');
        }
        $this->get($this->ritornoOidc($this->get('/accesso/oidc')))->assertRedirect();
        $this->assertAuthenticatedAs($utente, 'web');
    }

    /** @return array<string, string> il modulo «Sicurezza» com'è adesso, con questa scelta */
    private function sicurezza(bool $solo): array
    {
        return [
            'password' => 'password', 'AUTH_SOLO_SSO' => $solo ? '1' : '0', 'AUTH_LOGIN_ATTEMPTS' => '5', 'AUTH_LOCKOUT_MINUTES' => '1', 'AUTH_REMEMBER_DAYS' => '30', 'AUTH_RESET_MINUTES' => '60',
            'ZXCVBN_MIN_SCORE' => '3', 'SESSION_LIFETIME' => '120', 'SESSION_ENCRYPT' => '0', 'HONEYPOT_ENABLED' => '1', 'CSP_ENABLED' => '1', 'ACTIVITYLOG_ENABLED' => '1',
        ];
    }

    public function test_la_password_non_apre_piu_e_il_login_mostra_solo_i_servizi(): void
    {
        $this->get('/login')->assertOk()->assertSee('Accedi con Faro ID')->assertSee('entra con Faro ID')->assertDontSee('name="password"', false)->assertDontSee('Password dimenticata');
        foreach (['ada@faro.it' => 'password', 'super@faro.it' => 'password', 'nessuno@faro.it' => 'x'] as $email => $password) {
            // Stesso messaggio per tutti: non dice quali indirizzi esistono
            $this->post('/login', ['email' => $email, 'password' => $password])->assertSessionHasErrors(['email' => 'L\'accesso con password è spento: entra con Faro ID.']);
        }
        $this->assertGuest('web');

        $this->entraConSso($this->utente);
        $this->get('/dashboard')->assertOk();
    }

    public function test_il_servizio_e_il_pulsante_principale_solo_senza_la_password(): void
    {
        $pulsante = fn (): string => preg_match('#<a href="[^"]+/accesso/oidc" class="([^"]+)"#', (string) $this->get('/login')->assertOk()->getContent(), $t) === 1 ? $t[1] : '';
        $this->assertStringContainsString('btn-login', $pulsante());

        config(['sicurezza.solo_sso' => false]);
        $this->assertStringContainsString('btn-outline-secondary', $pulsante());
        $this->assertStringNotContainsString('btn-login', $pulsante());
    }

    public function test_la_pagina_di_accesso_va_da_sola_al_servizio(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('id="prosegui"', false);

        config(['sicurezza.solo_sso_diretto' => true]);
        $this->get('/login')->assertOk()->assertSee('<a href="'.route('oidc.accedi').'" id="prosegui"', false)->assertSee('Accesso con Faro ID');

        // Con la password accesa, o con due servizi, c'è da scegliere
        config(['sicurezza.solo_sso' => false]);
        $this->get('/login')->assertOk()->assertSee('name="password"', false)->assertDontSee('id="prosegui"', false);
        config(['sicurezza.solo_sso' => true, 'services.google' => ['client_id' => 'prova.apps', 'client_secret' => Crypt::encryptString('segreto'), 'domini' => 'faro.it']]);
        $this->get('/login')->assertOk()->assertSee('Accedi con Google')->assertDontSee('id="prosegui"', false);
        config(['services.google' => [], 'services.oidc.client_id' => null]);
        $this->get('/login')->assertOk()->assertSee('nessun altro servizio è attivo')->assertDontSee('id="prosegui"', false);
    }

    public function test_non_va_da_sola_dopo_un_uscita_o_con_un_messaggio(): void
    {
        // Spento, l'indirizzo dopo l'uscita resta quello di sempre
        $this->entraConSso($this->utente);
        $this->post('/logout')->assertRedirect('/login');

        config(['sicurezza.solo_sso_diretto' => true]);
        $this->entraConSso($this->utente);
        $this->post('/logout')->assertRedirect('/login?uscita=1');
        foreach (['/login?uscita=1', '/login?scaduta=1'] as $indirizzo) {
            $this->get($indirizzo)->assertOk()->assertSee('Accedi con Faro ID')->assertDontSee('id="prosegui"', false);
        }

        // Chi non può entrare legge il motivo, invece di girare fra le due pagine
        $this->dichiarazioni = ['sub' => 'mai-collegato'];
        // (niente assertSessionHasErrors: con le sessioni in JSON riapre la sessione e la pagina dopo perde gli errori)
        $this->get($this->ritornoOidc($this->get('/accesso/oidc')))->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('non è collegato a nessun utente')->assertDontSee('id="prosegui"', false);
        $this->get('/login')->assertOk()->assertSee('id="prosegui"', false);

        // Il messaggio conta anche se non è un errore
        $this->session(['status' => 'Fatto', '_flash' => ['old' => ['status'], 'new' => []]]);
        $this->get('/login')->assertOk()->assertSee('Fatto')->assertDontSee('id="prosegui"', false);
    }

    public function test_due_schede_partite_insieme_non_restano_entrambe_fuori(): void
    {
        config(['sicurezza.solo_sso_diretto' => true]);
        app(AccessoOidc::class)->collega($this->utente, self::SUB, '');
        $prima = $this->ritornoOidc($this->get('/accesso/oidc'));
        $seconda = $this->ritornoOidc($this->get('/accesso/oidc'));

        $this->get($prima)->assertRedirect('/login');
        $this->assertGuest('web');
        $this->get($seconda)->assertRedirect();
        $this->assertAuthenticatedAs($this->utente, 'web');

        // Lo stesso ritorno non vale due volte
        $this->post('/logout');
        $this->get($seconda)->assertRedirect('/login');
        $this->assertGuest('web');
    }

    public function test_dalla_verifica_in_due_passaggi_si_torna_a_una_pagina_ferma(): void
    {
        $this->view('auth.two-factor-challenge', ['errors' => new ViewErrorBag])->assertSee('href="'.route('login').'"', false);
        config(['sicurezza.solo_sso_diretto' => true]);
        $this->view('auth.two-factor-challenge', ['errors' => new ViewErrorBag])->assertSee('href="'.route('login', ['uscita' => 1]).'"', false);
    }

    public function test_andare_subito_al_servizio_si_accende_dalle_impostazioni(): void
    {
        $this->preparaEnv();
        $this->entraConSso($this->super);
        config(['sicurezza.solo_sso' => false]);

        $this->put('/impostazioni-sistema/sicurezza', ['AUTH_SOLO_SSO_DIRETTO' => '1'] + $this->sicurezza(false))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('true', $this->envScritto()['AUTH_SOLO_SSO_DIRETTO']);
    }

    public function test_senza_servizi_attivi_la_password_non_torna_valida(): void
    {
        config(['services.oidc.client_id' => null]);
        $this->get('/login')->assertOk()->assertSee('nessun altro servizio è attivo')->assertDontSee('name="password"', false);
        $this->post('/login', ['email' => 'super@faro.it', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_reimpostazione_e_cambio_password_bloccati(): void
    {
        $token = Password::broker('utenti')->createToken($this->utente);
        $hash = $this->utente->fresh()->password_hash;
        $nuova = ['password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48'];
        $this->get(route('password.request'))->assertRedirect('/login');
        $this->post(route('password.email'), ['email' => 'ada@faro.it'])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->get(route('password.reset', ['token' => $token]))->assertRedirect('/login');
        $this->post(route('password.update'), ['token' => $token, 'email' => 'ada@faro.it'] + $nuova)->assertRedirect('/login');
        $this->postJson(route('password.email'), ['email' => 'ada@faro.it'])->assertForbidden()->assertJsonPath('message', app(SoloSso::class)->messaggio());
        Notification::assertNothingSentTo($this->utente);

        $this->entraConSso($this->utente);
        $this->put(route('user-password.update'), ['current_password' => 'password'] + $nuova)->assertRedirect('/profilo')->assertSessionHas('error');
        $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect('/profilo');
        $this->assertFalse(session()->has('auth.password_confirmed_at'));
        $this->assertSame($hash, $this->utente->fresh()->password_hash);
        $this->get('/profilo')->assertOk()->assertDontSee('name="current_password"', false);
    }

    public function test_le_sessioni_aperte_con_la_password_si_chiudono_e_quelle_con_sso_restano(): void
    {
        config(['sicurezza.solo_sso' => false]);
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();

        // Anche se l'opzione viene scritta a mano nel .env
        config(['sicurezza.solo_sso' => true]);
        $this->get('/dashboard')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest('web');

        config(['sicurezza.solo_sso' => false]);
        $this->entraConSso($this->utente);
        config(['sicurezza.solo_sso' => true]);
        $this->get('/dashboard')->assertOk();

        // Il segno è di quella persona, non del browser
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->super)->get('/profilo')->assertRedirect('/login');
    }

    public function test_chi_ha_una_password_conferma_con_l_sso(): void
    {
        $this->entraConSso($this->utente);
        $this->assertFalse($this->utente->fresh()->senza_password);
        $this->get(route('password.confirm'))->assertOk()->assertSee('Conferma con Faro ID')->assertDontSee('name="password"', false);
        $this->dichiarazioni = ['auth_time' => time()];
        $this->get($this->ritornoOidc($this->get('/profilo/oidc/conferma')))->assertSessionHas('auth.password_confirmed_at');
        // E non si scollega dall'unico servizio che gli resta
        $this->delete('/profilo/oidc')->assertSessionHas('error');
        $this->assertNotNull($this->utente->fresh()->oidc_sub);
    }

    public function test_area_soci_invariata(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'socio@faro.it', 'password_hash' => 'Cavallo-Lampada-Nuvola-73']);
        $this->actingAs($socio, 'socio');
        $this->withSession(['associazione_id' => $this->associazione->id])->get('/area-soci')->assertDontSee('L\'accesso con password è spento');
        $this->assertTrue(auth('socio')->check());
    }

    public function test_dall_invito_non_si_sceglie_una_password(): void
    {
        $this->utente->forceFill(['invito_token' => hash('sha256', 'nonce-di-prova'), 'invito_scade_at' => now()->addDay()])->save();
        $invito = URL::temporarySignedRoute('invito.show', now()->addDay(), ['utente' => $this->utente->id, 'nonce' => 'nonce-di-prova']);
        $this->get($invito)->assertOk()->assertSee('Collega e accedi con Faro ID')->assertDontSee('name="password"', false);
        $this->post($invito, ['password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48'])->assertRedirect('/login');
        $this->assertNotNull($this->utente->fresh()->invito_token);

        config(['services.oidc.client_id' => null]);
        $this->get($invito)->assertOk()->assertSee('nessun servizio è attivo');
    }

    public function test_si_accende_solo_se_chi_salva_puo_ancora_entrare(): void
    {
        $this->preparaEnv();
        config(['sicurezza.solo_sso' => false]);
        $salva = fn () => $this->put('/impostazioni-sistema/sicurezza', $this->sicurezza(true));

        // Collegato ma entrato con la password; non collegato; nessun servizio attivo
        $this->actingAs($this->super);
        $salva()->assertSessionHas('error');
        $this->assertStringContainsString('resteresti fuori', session('error'));
        app(AccessoOidc::class)->collega($this->super, self::SUB, '');
        $this->actingAs($this->super->fresh());
        $salva()->assertSessionHas('error');
        $this->assertStringContainsString('Prima prova Faro ID', session('error'));
        config(['services.oidc.client_id' => null]);
        $salva()->assertSessionHas('error');
        $this->assertStringContainsString('almeno un servizio', session('error'));
        $this->assertArrayNotHasKey('AUTH_SOLO_SSO', $this->envScritto());
        $this->accendiOidc();
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        DB::table('utenti')->where('id', $this->utente->id)->update(['remember_token' => 'vecchio']);
        SessioneStaff::query()->create(['utente_id' => $this->utente->id, 'dispositivo' => 'x', 'descrizione' => 'Prova', 'ricordami' => true, 'ultimo_uso_at' => now()]);
        // L'accesso normale non basta: il provider deve saper confermare l'identità
        $this->entraConSso($this->super);
        $this->get('/impostazioni-sistema/sicurezza')->assertOk()->assertSee('Una persona attiva non ha ancora')->assertSee('Prova Faro ID');
        $salva()->assertSessionHas('error');
        $prova = fn () => $this->get($this->ritornoOidc($this->from('/impostazioni-sistema/sicurezza')->get('/profilo/oidc/conferma')));
        $prova()->assertSessionHas('error');
        $salva()->assertSessionHas('error');
        $this->dichiarazioni = ['auth_time' => time()];
        $prova()->assertRedirect('/impostazioni-sistema/sicurezza');
        $this->get('/impostazioni-sistema/sicurezza')->assertOk()->assertDontSee('Prova Faro ID');
        $this->assertArrayNotHasKey('AUTH_SOLO_SSO', $this->envScritto());
        $salva()->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('true', $this->envScritto()['AUTH_SOLO_SSO']);
        $this->assertNull($this->utente->fresh()->remember_token);
        $this->assertFalse(SessioneStaff::query()->where('utente_id', $this->utente->id)->value('ricordami'));
        $this->assertTrue(Activity::query()->where('description', 'like', 'Acceso «Solo SSO»%')->exists());
    }

    public function test_la_prova_vale_anche_per_chi_era_entrato_con_la_password(): void
    {
        $this->preparaEnv();
        config(['sicurezza.solo_sso' => false]);
        app(AccessoOidc::class)->collega($this->super, self::SUB, '');
        app(AccessoOidc::class)->collega($this->utente, 'sub-di-ada', '');
        $this->post('/login', ['email' => 'super@faro.it', 'password' => 'password'])->assertRedirect();
        $this->dichiarazioni = ['auth_time' => time()];
        $this->get($this->ritornoOidc($this->get('/profilo/oidc/conferma')))->assertSessionMissing('error');
        $this->put('/impostazioni-sistema/sicurezza', $this->sicurezza(true))->assertSessionMissing('error');
        config(['sicurezza.solo_sso' => true]);
        $this->get('/profilo')->assertOk();

        // Gli altri, finché hanno una password, confermano con quella
        config(['sicurezza.solo_sso' => false]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->utente->fresh())->get('/profilo/oidc/conferma')->assertNotFound();
    }

    public function test_con_google_serve_un_accesso_con_le_credenziali_di_adesso(): void
    {
        $this->preparaEnv();
        config(['sicurezza.solo_sso' => false, 'services.oidc.client_id' => null, 'services.google' => ['client_id' => 'prova.apps', 'client_secret' => Crypt::encryptString('segreto'), 'domini' => 'faro.it']]);
        $google = app(AccessoGoogle::class);
        $google->collega($this->super, '123', '');
        $this->actingAs($this->super->fresh());
        $salva = fn () => $this->put('/impostazioni-sistema/sicurezza', $this->sicurezza(true));
        $entra = function () use ($google): void {
            $richiesta = Request::create('/');
            $richiesta->setLaravelSession($this->app['session.store']);
            app(SoloSso::class)->segna($richiesta, $this->super, $google);
        };

        // Google non sa confermare l'identità: niente pulsante, basta rientrare
        $this->get('/impostazioni-sistema/sicurezza')->assertOk()->assertDontSee('Prova Google');
        $salva()->assertSessionHas('error');
        $this->assertStringContainsString('Prima esci e rientra', session('error'));

        // Entrato, ma poi il segreto cambia: quella prova non vale più
        $entra();
        config(['services.google.client_secret' => Crypt::encryptString('altro')]);
        $salva()->assertSessionHas('error');
        $entra();
        config(['services.google.domini' => 'altra.org']);
        $salva()->assertSessionHas('error');
        $entra();
        config(['services.google.domini' => 'altra.org, faro.it']);
        $salva()->assertSessionMissing('error');
        $this->assertSame('true', $this->envScritto()['AUTH_SOLO_SSO']);
    }

    public function test_da_acceso_non_si_salvano_credenziali_mai_provate(): void
    {
        $this->preparaEnv();
        $google = ['GOOGLE_LOGIN_CLIENT_ID' => 'prova.apps', 'GOOGLE_LOGIN_CLIENT_SECRET' => '', 'GOOGLE_LOGIN_DOMAINS' => 'faro.it'];
        config(['services.google' => ['client_id' => 'prova.apps', 'client_secret' => $this->segretoNellEnv('GOOGLE_LOGIN_CLIENT_SECRET', 'segreto'), 'domini' => 'faro.it'], 'services.oidc.client_id' => null]);
        app(AccessoGoogle::class)->collega($this->super, '123', '');
        $this->conCodice($this->super);
        $google['codice'] = '123456';
        $this->actingAs($this->super->fresh())->withSession([SoloSso::SESSIONE => $this->super->id]);

        foreach ([['GOOGLE_LOGIN_CLIENT_ID' => 'sbagliato.apps'], ['GOOGLE_LOGIN_CLIENT_SECRET' => 'sbagliato'], ['GOOGLE_LOGIN_DOMAINS' => 'altra.org']] as $sbagliato) {
            $this->put('/impostazioni-sistema/google', $sbagliato + $google)->assertSessionHas('error');
            $this->assertStringContainsString('chiuderebbe fuori tutti', session('error'));
        }
        $this->assertArrayNotHasKey('GOOGLE_LOGIN_CLIENT_ID', $this->envScritto());

        // Un dominio in più non toglie l'accesso a nessuno
        $this->put('/impostazioni-sistema/google', ['GOOGLE_LOGIN_DOMAINS' => 'faro.it, altra.org'] + $google)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('faro.it, altra.org', $this->envScritto()['GOOGLE_LOGIN_DOMAINS']);
    }

    public function test_da_acceso_non_si_spegne_il_servizio_con_cui_si_entra(): void
    {
        $this->preparaEnv();
        config(['services.oidc.client_secret' => $this->segretoNellEnv('OIDC_LOGIN_CLIENT_SECRET', 'segreto')]);
        $this->entraConSso($this->super);
        $this->withSession([SenzaPassword::SESSIONE => ['utente' => $this->super->id, 'quando' => now()->getTimestamp()]]);
        $dati = ['OIDC_LOGIN_ISSUER' => self::ISSUER, 'OIDC_LOGIN_CLIENT_ID' => self::CLIENT, 'OIDC_LOGIN_NAME' => 'Faro ID'];
        $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_CLIENT_ID' => ''] + $dati)->assertSessionHas('error');
        // Con un altro issuer il collegamento non vale più
        config(['services.oidc.host_privati' => 'sso.lan']);
        $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_ISSUER' => 'https://sso.lan/x'] + $dati)->assertSessionHas('error');
        $this->assertArrayNotHasKey('OIDC_LOGIN_ISSUER', $this->envScritto());
        // La configurazione di adesso è rimasta com'era
        $this->assertSame(self::CLIENT, config('services.oidc.client_id'));
        $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_NAME' => 'Faro'] + $dati)->assertSessionMissing('error')->assertSessionHasNoErrors();

        // Spegnerlo si può sempre
        $this->put('/impostazioni-sistema/sicurezza', $this->sicurezza(false))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('false', $this->envScritto()['AUTH_SOLO_SSO']);
        $this->assertTrue(Activity::query()->where('description', 'like', 'Spento «Solo SSO»%')->exists());
    }

    public function test_amministratori_creati_e_aggiornati_senza_password(): void
    {
        $this->entraConSso($this->super);
        $this->get(route('amministratori.index'))->assertOk()->assertDontSee('name="password"', false)->assertDontSee('name="invia_invito"', false);
        $dati = ['nome' => 'Ivo', 'cognome' => 'Sala', 'email' => 'ivo@faro.it', 'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'associazione_id' => $this->associazione->id];
        $this->post(route('amministratori.store'), $dati)->assertSessionHasNoErrors();
        $ivo = Utente::query()->where('email', 'ivo@faro.it')->sole();
        $this->assertNotNull($ivo->invito_token);
        Mail::assertQueued(InvitoAmministratoreMail::class, fn (InvitoAmministratoreMail $m): bool => $m->hasTo('ivo@faro.it'));

        // Una password mandata lo stesso viene ignorata; con una nuova email serve un nuovo invito
        app(AccessoOidc::class)->collega($ivo, 'sub-di-ivo', '');
        $hash = $ivo->fresh()->password_hash;
        $this->put(route('amministratori.update', $ivo), ['password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48'] + $dati)->assertSessionHasNoErrors();
        $this->assertSame($hash, $ivo->fresh()->password_hash);
        Mail::assertQueuedCount(1);
        $this->put(route('amministratori.update', $ivo), ['email' => 'ivo.sala@faro.it'] + $dati)->assertSessionHasNoErrors();
        $this->assertNull($ivo->fresh()->oidc_sub);
        Mail::assertQueued(InvitoAmministratoreMail::class, fn (InvitoAmministratoreMail $m): bool => $m->hasTo('ivo.sala@faro.it'));
    }

    public function test_email_e_password_nuove_insieme_non_mandano_un_invito(): void
    {
        config(['sicurezza.solo_sso' => false]);
        $this->utente->forceFill(['senza_password' => true])->save();
        $dati = ['nome' => 'Ada', 'cognome' => 'Sala', 'email' => 'ada.sala@faro.it', 'ruolo' => Utente::RUOLO_OPERATORE, 'associazione_id' => $this->associazione->id];
        $this->actingAs($this->super)->put(route('amministratori.update', $this->utente), ['password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48'] + $dati)
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Amministratore aggiornato con successo.');
        $this->assertNull($this->utente->fresh()->invito_token);
        $this->assertFalse($this->utente->fresh()->senza_password);
        Mail::assertNothingQueued();
    }

    public function test_se_l_invito_non_parte_il_super_admin_lo_sa(): void
    {
        $this->entraConSso($this->super);
        $this->mock(InvitoStaff::class, fn (MockInterface $m) => $m->shouldReceive('invia')->twice()->andReturnFalse());
        $dati = ['nome' => 'Circolo Vela', 'email' => 'info@vela.it', 'attiva' => '1', 'create_admin' => '1', 'admin_nome' => 'Piero', 'admin_cognome' => 'Sala', 'admin_email' => 'piero@vela.it'];
        $this->post(route('associazioni.store'), $dati)->assertSessionHas('success')->assertSessionHas('warning', fn (?string $w): bool => str_contains((string) $w, 'L\'invito a piero@vela.it non è partito'));
        $this->put(route('associazioni.update', Associazione::query()->where('email', 'info@vela.it')->sole()), ['admin_email' => 'nora@vela.it'] + $dati)
            ->assertSessionHas('warning', fn (?string $w): bool => str_contains((string) $w, 'L\'invito a nora@vela.it non è partito'));
    }

    public function test_admin_creato_con_l_associazione_riceve_l_invito(): void
    {
        $this->entraConSso($this->super);
        $this->get(route('associazioni.index'))->assertOk()->assertDontSee('name="admin_password"', false)->assertSee('Riceve un invito via email');
        $this->post(route('associazioni.store'), ['nome' => 'Circolo Vela', 'email' => 'info@vela.it', 'attiva' => '1', 'create_admin' => '1', 'admin_nome' => 'Piero', 'admin_cognome' => 'Sala', 'admin_email' => 'piero@vela.it'])->assertSessionHasNoErrors();
        $this->assertNotNull(Utente::query()->where('email', 'piero@vela.it')->sole()->invito_token);
        Mail::assertQueued(InvitoAmministratoreMail::class, fn (InvitoAmministratoreMail $m): bool => $m->hasTo('piero@vela.it'));
    }

    public function test_emergenza_da_riga_di_comando(): void
    {
        $this->preparaEnv();
        $this->artisan('admin:recupera-accesso', ['email' => 'super@faro.it'])->expectsOutputToContain('questo link non si apre')->assertSuccessful();
        $this->artisan('admin:recupera-accesso', ['--disattiva-solo-sso' => true])->expectsOutputToContain('«Solo SSO» è spento')->assertSuccessful();
        $this->assertSame('false', $this->envScritto()['AUTH_SOLO_SSO']);

        config(['sicurezza.solo_sso' => false]);
        $this->artisan('admin:recupera-accesso', ['--disattiva-solo-sso' => true])->expectsOutputToContain('già spento')->assertSuccessful();
        $this->artisan('admin:recupera-accesso', ['email' => 'super@faro.it'])->doesntExpectOutputToContain('questo link non si apre')->assertSuccessful();
        $this->post('/login', ['email' => 'super@faro.it', 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($this->super, 'web');
    }

    public function test_spento_non_cambia_nulla(): void
    {
        config(['sicurezza.solo_sso' => false]);
        $this->assertFalse(SoloSso::attivo());
        $this->get('/login')->assertOk()->assertSee('name="password"', false)->assertSee('Accedi con Faro ID');
        $this->get(route('password.request'))->assertOk();
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();
    }
}
