<?php

namespace Tests\Feature\Auth;

use App\Models\Accesso;
use App\Models\Associazione;
use App\Models\Utente;
use App\Notifications\Auth\AccountCollegatoUtente;
use App\Services\Accesso\AccessoGoogle;
use App\Services\Accesso\ClienteGoogle;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Accesso degli operatori con Google (#210). Google è simulato: la classe che
 * gli parla è provata a parte in ClienteGoogleTest.
 */
class AccessoGoogleTest extends TestCase
{
    use RefreshDatabase;

    private const SUB = '110169484474386276334';

    private Associazione $associazione;

    private Utente $utente;

    /** @var array<string, mixed> dichiarazioni che Google restituisce, oltre al nonce giusto */
    private array $google = ['sub' => self::SUB, 'email' => 'ada@faro.it', 'email_verified' => true, 'hd' => 'faro.it'];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['services.google' => ['client_id' => 'prova.apps', 'client_secret' => Crypt::encryptString('segreto'), 'domini' => 'Faro.it, altra.org']]);

        $this->app->instance(ClienteGoogle::class, new class(fn (): array => $this->google) extends ClienteGoogle
        {
            private string $nonce = '';

            public function __construct(private readonly \Closure $dati) {}

            public function indirizzo(string $clientId, string $segreto, string $stato, string $nonce, string $dominio): string
            {
                $this->nonce = $nonce;

                return 'https://accounts.google.com/prova?'.http_build_query(['client_id' => $clientId, 'state' => $stato, 'hd' => $dominio]);
            }

            public function dichiarazioni(string $clientId, string $segreto, string $codice): array
            {
                if ($segreto !== 'segreto' || $codice !== 'codice-buono') {
                    throw new RuntimeException('invalid_grant');
                }

                return ($this->dati)() + ['nonce' => $this->nonce];
            }
        });

        $this->associazione = Associazione::factory()->create();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'email' => 'ada@faro.it']);
    }

    private function collegato(?Utente $utente = null): Utente
    {
        $utente ??= $this->utente;
        app(AccessoGoogle::class)->collega($utente, self::SUB, 'ada@faro.it');

        return $utente;
    }

    /**
     * Va su Google e torna.
     *
     * @param  array<string, string>  $sopra
     * @return TestResponse<Response>
     */
    private function passaDaGoogle(string $partenza = '/accesso/google', array $sopra = []): TestResponse
    {
        $query = $this->versoGoogle($partenza);

        return $this->get('/accesso/google/completa?'.http_build_query($sopra + ['code' => 'codice-buono', 'state' => $query['state']]));
    }

    /**
     * Dal login un reindirizzamento; dal profilo una pagina nostra, perché la
     * CSP fermerebbe quello che segue il modulo della password.
     *
     * @return array<string, string> parametri dell'indirizzo di Google
     */
    private function versoGoogle(string $partenza): array
    {
        $risposta = $this->get($partenza);
        if ($partenza === '/profilo/google/collega') {
            $this->assertSame(1, preg_match('/<a href="([^"]+)" id="prosegui"/', (string) $risposta->assertOk()->getContent(), $trovato));
            $verso = html_entity_decode($trovato[1]);
        } else {
            $verso = (string) $risposta->assertRedirect()->headers->get('Location');
        }
        $this->assertStringStartsWith('https://accounts.google.com/', $verso);
        parse_str((string) parse_url($verso, PHP_URL_QUERY), $query);

        return $query;
    }

    private function assertRifiutato(TestResponse $risposta, string $messaggio): void
    {
        $risposta->assertRedirect('/login')->assertSessionHasErrors(['google']);
        $this->assertStringContainsString($messaggio, session('errors')->first('google'));
        $this->assertGuest('web');
    }

    public function test_dal_profilo_si_collega_poi_si_entra_e_si_scollega(): void
    {
        // Collegamento: prima la password
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/profilo')->assertOk()->assertSee('Collega account Google');
        $this->get('/profilo/google/collega')->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect('/profilo/google/collega');
        $this->passaDaGoogle('/profilo/google/collega')->assertRedirect('/profilo')->assertSessionHas('success');
        $this->assertSame(self::SUB, $this->utente->fresh()->google_sub);
        Notification::assertSentToTimes($this->utente, AccountCollegatoUtente::class, 1);
        $avviso = (new AccountCollegatoUtente('Google', 'ada@faro.it'))->toMail($this->utente);
        $this->assertStringContainsString('ada@faro.it', implode(' ', $avviso->introLines));
        $this->assertStringEndsWith('/profilo', (string) $avviso->actionUrl);
        $this->get('/profilo')->assertSee('ada@faro.it')->assertSee('Scollega');
        $this->post('/logout');

        // Ingresso: conta il «sub», l'email su Google può cambiare
        $this->google['email'] = 'nuovo.indirizzo@faro.it';
        $this->get('/login')->assertOk()->assertSee(route('google.accedi'));
        $this->get('/soci')->assertRedirect('/login');
        $prima = session()->getId();
        $this->passaDaGoogle()->assertRedirect(url('/soci'));
        $this->assertAuthenticatedAs($this->utente, 'web');
        $this->assertNotSame($prima, session()->getId());
        $this->assertSame($this->associazione->id, session('associazione_id'));
        $this->assertSame(2, Accesso::query()->withoutGlobalScopes()->where('esito', Accesso::ESITO_LOGIN)->where('autenticabile_id', $this->utente->id)->count());

        // Entrare con Google non vale come conferma della password
        $this->delete('/profilo/google')->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm.store'), ['password' => 'password']);
        $this->delete('/profilo/google')->assertRedirect('/profilo');
        $this->assertNull($this->utente->fresh()->google_sub);
        $this->post('/logout');
        $this->assertRifiutato($this->passaDaGoogle(), 'non è collegato');
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password'])->assertRedirect('/dashboard');
    }

    public function test_spento_finche_manca_qualcosa(): void
    {
        $this->collegato();
        foreach (['client_id' => null, 'client_secret' => 'scritto-a-mano', 'domini' => ' , '] as $chiave => $valore) {
            $prima = config('services.google.'.$chiave);
            config(['services.google.'.$chiave => $valore]);
            $this->get('/login')->assertOk()->assertDontSee('Accedi con Google');
            $this->get('/accesso/google')->assertNotFound();
            config(['services.google.'.$chiave => $prima]);
        }

        // Chi è già collegato può comunque scollegarsi
        config(['services.google.client_id' => null]);
        $this->actingAs($this->utente)->get('/profilo')->assertOk()->assertSee('è spento')->assertSee('Scollega');
    }

    public function test_account_non_collegato_non_entra_nemmeno_con_la_stessa_email(): void
    {
        // Anche con un invito mai accettato: nessun abbinamento per email
        $this->utente->forceFill(['invito_token' => hash('sha256', 'x'), 'invito_scade_at' => now()->addDay()])->save();
        $utenti = Utente::query()->count();

        $this->assertRifiutato($this->passaDaGoogle(), 'non è collegato');
        $this->assertSame($utenti, Utente::query()->count());
        $this->assertNull($this->utente->fresh()->google_sub);
        $this->assertSame('ada@faro.it', Accesso::query()->withoutGlobalScopes()->where('esito', Accesso::ESITO_FALLITO)->sole()->email_tentata);
    }

    public function test_dominio_controllato_sul_server_e_non_dall_email(): void
    {
        $this->collegato();
        foreach ([['hd' => 'estraneo.it'], ['hd' => null], ['email_verified' => false]] as $sbagliate) {
            $giuste = $this->google;
            $this->google = $sbagliate + $giuste;
            $this->assertRifiutato($this->passaDaGoogle(), 'dominio ammesso');
            $this->google = $giuste;
        }

        $this->google['hd'] = 'ALTRA.org';
        $this->passaDaGoogle()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->utente, 'web');
    }

    public function test_stato_nonce_scadenza_e_risposta_usata_due_volte(): void
    {
        $this->collegato();
        $this->assertRifiutato($this->get('/accesso/google/completa?code=codice-buono&state=x'), 'scaduta');
        $this->assertRifiutato($this->passaDaGoogle(sopra: ['state' => 'altro']), 'scaduta');
        $this->assertRifiutato($this->passaDaGoogle(sopra: ['error' => 'access_denied']), 'annullato');
        $this->assertRifiutato($this->passaDaGoogle(sopra: ['code' => 'codice-falso']), 'non ha confermato');

        $giuste = $this->google;
        $this->google['nonce'] = 'di-un-altra-richiesta';
        $this->assertRifiutato($this->passaDaGoogle(), 'non è valida');
        $this->google = $giuste;

        $verso = (string) $this->get('/accesso/google')->headers->get('Location');
        parse_str((string) parse_url($verso, PHP_URL_QUERY), $query);
        $ritorno = '/accesso/google/completa?'.http_build_query(['code' => 'codice-buono', 'state' => $query['state']]);
        $this->travel(11)->minutes();
        $this->assertRifiutato($this->get($ritorno), 'scaduta');
        $this->travelBack();

        $this->passaDaGoogle()->assertRedirect('/dashboard');
        $this->post('/logout');
        $this->assertRifiutato($this->get($ritorno), 'scaduta');
    }

    public function test_utente_disattivato_non_entra(): void
    {
        // Direttamente nel database: dal pannello la disattivazione toglie anche il collegamento
        $this->collegato();
        DB::table('utenti')->where('id', $this->utente->id)->update(['attivo' => false]);

        $this->assertRifiutato($this->passaDaGoogle(), 'disattivato');
        $this->assertSame(1, Accesso::query()->withoutGlobalScopes()->where('esito', Accesso::ESITO_FALLITO)->where('autenticabile_id', $this->utente->id)->count());
    }

    public function test_operatore_con_l_accesso_terminato_non_entra(): void
    {
        $this->collegato();
        DB::table('utenti')->where('id', $this->utente->id)->update(['ruolo' => Utente::RUOLO_OPERATORE, 'accesso_fino_al' => now('Europe/Rome')->subDay()->toDateString()]);

        $this->assertRifiutato($this->passaDaGoogle(), 'terminato');
    }

    public function test_doppio_fattore_richiesto_anche_con_google(): void
    {
        $chiave = (new Google2FA)->generateSecretKey();
        $super = Utente::factory()->superAdmin()->create();
        $super->forceFill(['two_factor_secret' => encrypt($chiave), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
        $this->collegato($super);

        $this->passaDaGoogle()->assertRedirect(route('two-factor.login'));
        $this->assertGuest('web');
        $this->get('/dashboard')->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->assertGuest('web');

        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($chiave)]);
        $this->assertAuthenticatedAs($super, 'web');
    }

    public function test_super_admin_senza_doppio_fattore_resta_fermo_sul_profilo(): void
    {
        config(['sicurezza.super_admin_2fa_obbligatoria' => true]);
        $super = $this->collegato(Utente::factory()->superAdmin()->create());

        $this->passaDaGoogle();
        $this->assertAuthenticatedAs($super, 'web');
        $this->get('/dashboard')->assertRedirect(route('profile.show'));
        $this->get('/profilo/google/collega')->assertRedirect(route('profile.show'));
    }

    public function test_un_account_google_vale_per_un_solo_utente(): void
    {
        $this->collegato();
        $altro = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($altro)->withSession(['auth.password_confirmed_at' => time()]);
        $this->passaDaGoogle('/profilo/google/collega')->assertRedirect('/profilo')
            ->assertSessionHas('error', 'Questo account Google è già collegato a un altro utente.');
        $this->assertNull($altro->fresh()->google_sub);
    }

    public function test_il_collegamento_vale_solo_per_chi_lo_ha_chiesto(): void
    {
        $altro = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->utente)->withSession(['auth.password_confirmed_at' => time()]);
        $query = $this->versoGoogle('/profilo/google/collega');

        $this->actingAs($altro)->get('/accesso/google/completa?'.http_build_query(['code' => 'codice-buono', 'state' => $query['state']]))
            ->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertSame(0, Utente::query()->whereNotNull('google_sub')->count());
    }

    public function test_il_collegamento_cade_quando_l_account_cambia_mano(): void
    {
        $this->collegato()->update(['email' => 'altra.persona@faro.it']);
        $this->assertNull($this->utente->fresh()->google_sub);

        $this->collegato()->update(['attivo' => false]);
        $this->assertNull($this->utente->fresh()->google_sub);
        $this->utente->update(['attivo' => true]);

        // Password imposta dal super admin
        $this->collegato();
        $this->actingAs(Utente::factory()->superAdmin()->create());
        $this->utente->update(['password_hash' => 'Imposta-dal-super-1']);
        $this->assertNull($this->utente->fresh()->google_sub);
        $this->post('/logout');

        // Recupero password
        $this->collegato();
        $nuova = 'Cavallo-Lampada-Nuvola-73';
        $this->post('/reset-password', ['token' => Password::broker('utenti')->createToken($this->utente), 'email' => $this->utente->email, 'password' => $nuova, 'password_confirmation' => $nuova])
            ->assertSessionHasNoErrors();
        $this->assertNull($this->utente->fresh()->google_sub);

        // Chi cambia la propria password resta collegato
        $utente = $this->collegato($this->utente->fresh());
        $this->actingAs($utente)->put('/user/password', ['current_password' => $nuova, 'password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48'])
            ->assertSessionHasNoErrors();
        $this->assertSame(self::SUB, $utente->fresh()->google_sub);
    }

    public function test_pagina_di_ritorno_senza_sessione(): void
    {
        $risposta = $this->get('/accesso/google/ritorno?'.http_build_query(['code' => 'abc', 'state' => '"><script>', 'altro' => 'no', 'error' => ['x']]))->assertOk();

        // Il cookie «strict» non arriva da Google: aprire una sessione qui cancellerebbe quella vera
        $this->assertSame([], $risposta->headers->getCookies());
        $risposta->assertSee(route('google.completa', ['code' => 'abc', 'state' => '"><script>']))->assertDontSee('altro=no');
        $this->assertStringNotContainsString('"><script>', (string) $risposta->getContent());
        $this->assertStringContainsString('no-store', (string) $risposta->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-referrer', (string) $risposta->getContent());
    }

    public function test_tentativi_limitati(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->get('/accesso/google/completa')->assertRedirect('/login');
        }
        $this->get('/accesso/google/completa')->assertTooManyRequests();
        $this->get('/accesso/google')->assertTooManyRequests();
    }

    public function test_credenziali_solo_dal_super_admin_e_cifrate(): void
    {
        $file = storage_path('framework/testing/env-google-test');
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, "APP_NAME=Prova\n");
        config(['installer.env_file' => $file]);
        $dati = ['GOOGLE_LOGIN_CLIENT_ID' => '123-abc.apps.googleusercontent.com', 'GOOGLE_LOGIN_CLIENT_SECRET' => 'GOCSPX-prova', 'GOOGLE_LOGIN_DOMAINS' => 'faro.it, altra.org', 'password' => 'password'];

        try {
            $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
            $this->actingAs($admin)->get('/impostazioni-sistema/google')->assertForbidden();
            $this->actingAs($admin)->put('/impostazioni-sistema/google', $dati)->assertForbidden();

            $this->actingAs(Utente::factory()->superAdmin()->create());
            $this->get('/impostazioni-sistema/google')->assertOk()->assertSee(route('google.ritorno'));
            $this->put('/impostazioni-sistema/google', ['GOOGLE_LOGIN_DOMAINS' => 'non un dominio'])->assertSessionHasErrors('GOOGLE_LOGIN_DOMAINS');
            $this->put('/impostazioni-sistema/google', $dati)->assertSessionHasNoErrors();

            $this->assertStringNotContainsString('GOCSPX', (string) file_get_contents($file));
            $salvato = (string) Dotenv::parse((string) file_get_contents($file))['GOOGLE_LOGIN_CLIENT_SECRET'];
            $this->assertSame('GOCSPX-prova', Crypt::decryptString($salvato));
            $this->get('/impostazioni-sistema/google')->assertSee('impostata')->assertDontSee($salvato);

            // Lasciato vuoto resta quello di prima, senza cifrarlo due volte
            $this->put('/impostazioni-sistema/google', ['GOOGLE_LOGIN_CLIENT_SECRET' => ''] + $dati);
            $this->assertSame($salvato, Dotenv::parse((string) file_get_contents($file))['GOOGLE_LOGIN_CLIENT_SECRET']);
        } finally {
            @unlink($file);
            File::deleteDirectory(base_path('storage/framework/testing/env-copie'));
        }
    }
}
