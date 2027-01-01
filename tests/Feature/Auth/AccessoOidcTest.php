<?php

namespace Tests\Feature\Auth;

use App\Models\Accesso;
use App\Models\Associazione;
use App\Models\Utente;
use App\Notifications\Auth\AccountCollegatoUtente;
use App\Services\Accesso\AccessoOidc;
use App\Services\Esportazione\MappaDati;
use App\Services\Sistema\EnvEditor;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Accesso degli operatori con il provider OpenID Connect (#304), dal pulsante all'ID token firmato. */
class AccessoOidcTest extends TestCase
{
    use ProviderOidcFinto, RefreshDatabase;

    private Associazione $associazione;

    private Utente $utente;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->accendiOidc();
        $this->associazione = Associazione::factory()->create();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'email' => 'ada@faro.it']);
    }

    private function collegato(?Utente $utente = null): Utente
    {
        $utente ??= $this->utente;
        app(AccessoOidc::class)->collega($utente, self::SUB, 'ada@faro.it');

        return $utente;
    }

    /**
     * Va dal provider e torna.
     *
     * @param  array<string, string>  $sopra
     * @return TestResponse<Response>
     */
    private function passa(string $partenza = '/accesso/oidc', array $sopra = []): TestResponse
    {
        return $this->get($this->ritorno($partenza, $sopra));
    }

    /** @param  array<string, string>  $sopra */
    private function ritorno(string $partenza = '/accesso/oidc', array $sopra = []): string
    {
        return $this->ritornoOidc($this->get($partenza), $sopra);
    }

    private function assertRifiutato(TestResponse $risposta, string $messaggio): void
    {
        $risposta->assertRedirect('/login')->assertSessionHasErrors(['oidc']);
        $this->assertStringContainsString($messaggio, session('errors')->first('oidc'));
        $this->assertGuest('web');
    }

    public function test_dal_profilo_si_collega_poi_si_entra_e_si_scollega(): void
    {
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->get('/profilo')->assertOk()->assertSee('Collega account Faro ID');
        $this->get('/profilo/oidc/collega')->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect('/profilo/oidc/collega');
        // Authelia e Zitadel non mettono l'email nel token: si collega lo stesso
        $this->passa('/profilo/oidc/collega')->assertRedirect('/profilo')->assertSessionHas('success');
        $fresco = $this->utente->fresh();
        $this->assertSame([self::ISSUER, self::SUB, null], [$fresco->oidc_issuer, $fresco->oidc_sub, $fresco->oidc_email]);
        Notification::assertSentToTimes($this->utente, AccountCollegatoUtente::class, 1);
        $this->assertStringContainsString('l\'account Faro ID.', implode(' ', (new AccountCollegatoUtente('Faro ID', ''))->toMail($this->utente)->introLines));
        $this->assertTrue(Activity::query()->where('log_name', 'sicurezza')->where('description', 'like', 'Collegato un account Faro ID%')->exists());
        $this->get('/profilo')->assertOk()->assertSee('Scollegare l\'account Faro ID', false);
        $this->post('/logout');

        $this->get('/login')->assertOk()->assertSee(route('oidc.accedi'))->assertSee('Accedi con Faro ID');
        $this->get('/soci')->assertRedirect('/login');
        $prima = session()->getId();
        $this->passa()->assertRedirect(url('/soci'));
        $this->assertAuthenticatedAs($this->utente, 'web');
        $this->assertNotSame($prima, session()->getId());

        // Entrare con l'SSO non vale come conferma della password
        $this->delete('/profilo/oidc')->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm.store'), ['password' => 'password']);
        $this->delete('/profilo/oidc')->assertRedirect('/profilo');
        $this->assertNull($this->utente->fresh()->oidc_sub);
        $this->assertNull($this->utente->fresh()->oidc_issuer);
        $this->post('/logout');
        $this->assertRifiutato($this->passa(), 'non è collegato');
    }

    public function test_spento_finche_manca_qualcosa_o_il_segreto_non_si_legge(): void
    {
        $this->collegato();
        foreach (['issuer' => null, 'client_id' => ' ', 'client_secret' => 'scritto-a-mano'] as $chiave => $valore) {
            $prima = config('services.oidc.'.$chiave);
            config(['services.oidc.'.$chiave => $valore]);
            $this->get('/login')->assertOk()->assertDontSee('Accedi con Faro ID');
            $this->get('/accesso/oidc')->assertNotFound();
            config(['services.oidc.'.$chiave => $prima]);
        }

        // Il segreto è facoltativo, il nome anche
        config(['services.oidc.client_secret' => null, 'services.oidc.nome' => '']);
        $this->get('/login')->assertSee('Accedi con Single Sign-On');
        $this->passa()->assertRedirect('/dashboard');

        config(['services.oidc.client_id' => null]);
        $this->get('/profilo')->assertOk()->assertSee('è spento')->assertSee('Scollega');
    }

    public function test_account_non_collegato_non_entra_nemmeno_con_la_stessa_email(): void
    {
        $this->dichiarazioni = ['email' => 'ada@faro.it', 'email_verified' => true];
        $utenti = Utente::query()->count();

        $this->assertRifiutato($this->passa(), 'non è collegato');
        $this->assertSame($utenti, Utente::query()->count());
        $this->assertNull($this->utente->fresh()->oidc_sub);
        $this->assertSame('ada@faro.it', Accesso::query()->withoutGlobalScopes()->where('esito', Accesso::ESITO_FALLITO)->sole()->email_tentata);
    }

    public function test_il_collegamento_vale_per_quel_provider_e_quelle_maiuscole(): void
    {
        $this->collegato();
        $this->dichiarazioni = ['sub' => strtolower(self::SUB)];
        $this->assertRifiutato($this->passa(), 'non è collegato');
        $this->dichiarazioni = [];

        // Stesso «sub», ma dato dal provider di prima
        DB::table('utenti')->where('id', $this->utente->id)->update(['oidc_issuer' => 'https://vecchio.faro.it/']);
        $this->assertRifiutato($this->passa(), 'non è collegato');
        $this->actingAs($this->utente->fresh())->get('/profilo')->assertSee('un provider che non si usa più');
    }

    public function test_stato_nonce_scadenza_e_risposta_usata_due_volte(): void
    {
        $this->collegato();
        $this->assertRifiutato($this->get('/accesso/oidc/completa?code=codice-buono&state=x'), 'scaduta');
        $this->assertRifiutato($this->passa(sopra: ['state' => 'altro']), 'scaduta');
        $this->assertRifiutato($this->passa(sopra: ['error' => 'access_denied']), 'annullato');
        $this->assertRifiutato($this->passa(sopra: ['code' => 'codice-falso']), 'non ha confermato');

        foreach ([['nonce' => 'di-un-altra-richiesta'], ['nonce' => null], ['sub' => str_repeat('a', 256)]] as $sbagliate) {
            $this->dichiarazioni = $sbagliate;
            $this->assertRifiutato($this->passa(), 'non è valida');
        }
        $this->dichiarazioni = [];

        $ritorno = $this->ritorno();
        $this->travel(11)->minutes();
        $this->assertRifiutato($this->get($ritorno), 'scaduta');
        $this->travelBack();

        $ritorno = $this->ritorno();
        $this->get($ritorno)->assertRedirect('/dashboard');
        $this->post('/logout');
        $this->assertRifiutato($this->get($ritorno), 'scaduta');
    }

    public function test_provider_che_non_risponde(): void
    {
        $this->scoperta = ['issuer' => 'https://altro.it'];
        $this->assertRifiutato($this->get('/accesso/oidc'), 'Faro ID non risponde');

        $this->actingAs($this->utente)->withSession(['auth.password_confirmed_at' => time()])
            ->get('/profilo/oidc/collega')->assertRedirect('/profilo')->assertSessionHas('error');
    }

    public function test_utente_disattivato_o_scaduto_non_entra(): void
    {
        $this->collegato();
        DB::table('utenti')->where('id', $this->utente->id)->update(['attivo' => false]);
        $this->assertRifiutato($this->passa(), 'disattivato');
        DB::table('utenti')->where('id', $this->utente->id)->update(['attivo' => true, 'accesso_fino_al' => now('Europe/Rome')->subDay()->toDateString()]);
        $this->assertRifiutato($this->passa(), 'terminato');
    }

    public function test_doppio_fattore_richiesto_anche_con_l_sso(): void
    {
        $chiave = (new Google2FA)->generateSecretKey();
        $super = Utente::factory()->superAdmin()->create();
        $super->forceFill(['two_factor_secret' => encrypt($chiave), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
        $this->collegato($super);

        $this->passa()->assertRedirect(route('two-factor.login'));
        $this->assertGuest('web');
        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($chiave)]);
        $this->assertAuthenticatedAs($super, 'web');
    }

    public function test_un_account_vale_per_un_solo_utente_e_solo_per_chi_lo_ha_chiesto(): void
    {
        $altro = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->utente)->withSession(['auth.password_confirmed_at' => time()]);
        $ritorno = $this->ritorno('/profilo/oidc/collega');
        $this->actingAs($altro)->get($ritorno)->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertSame(0, Utente::query()->whereNotNull('oidc_sub')->count());

        $this->collegato();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->passa('/profilo/oidc/collega')->assertRedirect('/profilo')
            ->assertSessionHas('error', 'Questo account Faro ID è già collegato a un altro utente.');
        $this->assertNull($altro->fresh()->oidc_sub);
    }

    public function test_il_collegamento_cade_quando_l_account_cambia_mano(): void
    {
        $vuoto = fn (): bool => array_filter($this->utente->fresh()->only(['oidc_issuer', 'oidc_sub', 'oidc_email'])) === [];

        $this->collegato()->update(['email' => 'altra.persona@faro.it']);
        $this->assertTrue($vuoto());
        $this->collegato()->update(['attivo' => false]);
        $this->assertTrue($vuoto());
        $this->utente->update(['attivo' => true]);

        $this->collegato();
        $this->actingAs(Utente::factory()->superAdmin()->create());
        $this->utente->update(['password_hash' => 'Imposta-dal-super-1']);
        $this->assertTrue($vuoto());

        // Chi cambia la propria password resta collegato
        $this->collegato();
        $this->actingAs($this->utente)->put('/user/password', ['current_password' => 'Imposta-dal-super-1', 'password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48'])
            ->assertSessionHasNoErrors();
        $this->assertFalse($vuoto());
    }

    public function test_l_identita_non_esce_da_serializzazione_registro_ed_esportazione(): void
    {
        $colonne = ['oidc_issuer', 'oidc_sub', 'oidc_email'];
        $this->collegato();

        $this->assertSame([], array_intersect($colonne, array_keys($this->utente->fresh()->toArray())));
        $this->assertSame($colonne, array_values(array_intersect($colonne, MappaDati::SEGRETE['utenti'])));
        $this->assertStringNotContainsString(self::SUB, (string) Activity::query()->get()->toJson());
    }

    public function test_pagina_di_ritorno_senza_sessione(): void
    {
        $risposta = $this->get('/accesso/oidc/ritorno?'.http_build_query(['code' => 'abc', 'state' => '"><script>', 'altro' => 'no']))->assertOk();

        $this->assertSame([], $risposta->headers->getCookies());
        $risposta->assertSee(route('oidc.completa', ['code' => 'abc', 'state' => '"><script>']))->assertSee('Accesso con Faro ID')->assertDontSee('altro=no');
    }

    public function test_tentativi_limitati_a_parte_da_google(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->get('/accesso/oidc/completa')->assertRedirect('/login');
        }
        $this->get('/accesso/oidc')->assertTooManyRequests();
        $this->get('/accesso/google/completa')->assertRedirect('/login');
    }

    public function test_impostazioni_solo_dal_super_admin_con_segreto_cifrato(): void
    {
        // Anche le copie del .env vanno nella cartella temporanea: quella vera non si tocca
        $cartella = (new TemporaryDirectory)->deleteWhenDestroyed()->create();
        $file = $cartella->path('prova.env');
        file_put_contents($file, "APP_NAME=Prova\n");
        config(['installer.env_file' => $file]);
        $this->app->instance(EnvEditor::class, new class($cartella->path('copie')) extends EnvEditor
        {
            public function __construct(private readonly string $copie) {}

            public function backupDirectory(): string
            {
                return $this->copie;
            }
        });
        $dati = ['OIDC_LOGIN_ISSUER' => self::ISSUER, 'OIDC_LOGIN_CLIENT_ID' => self::CLIENT, 'OIDC_LOGIN_CLIENT_SECRET' => 'chiaro-1', 'OIDC_LOGIN_NAME' => 'Faro ID', 'password' => 'password'];

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin)->put('/impostazioni-sistema/oidc', $dati)->assertForbidden();

        $this->actingAs(Utente::factory()->superAdmin()->create());
        $this->get('/impostazioni-sistema/oidc')->assertOk()->assertSee(route('oidc.ritorno'))->assertSee('Signing Key');
        foreach (['http://sso.faro.it', 'https://10.0.0.5/realms/x', 'https://sso.lan', self::ISSUER.'?a=1', 'non un indirizzo'] as $issuer) {
            $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_ISSUER' => $issuer] + $dati)->assertSessionHasErrors('OIDC_LOGIN_ISSUER');
        }
        config(['services.oidc.host_privati' => 'sso.lan']);
        $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_ISSUER' => 'https://sso.lan/realms/x'] + $dati)->assertSessionHasNoErrors();
        $this->put('/impostazioni-sistema/oidc', $dati)->assertSessionHasNoErrors();

        $salvato = Dotenv::parse((string) file_get_contents($file));
        // La barra finale conta: Authentik la dichiara così
        $this->assertSame([self::ISSUER, self::CLIENT, 'Faro ID'], [$salvato['OIDC_LOGIN_ISSUER'], $salvato['OIDC_LOGIN_CLIENT_ID'], $salvato['OIDC_LOGIN_NAME']]);
        $this->assertSame('chiaro-1', Crypt::decryptString((string) $salvato['OIDC_LOGIN_CLIENT_SECRET']));
    }

    public function test_il_provider_si_chiama_solo_quando_serve(): void
    {
        $this->get('/login')->assertOk();
        $this->actingAs($this->utente)->get('/profilo')->assertOk();
        Http::assertNothingSent();
    }

    public function test_identificativo_lungo_e_risposta_senza_codice(): void
    {
        $this->assertRifiutato($this->passa(sopra: ['code' => '']), 'annullato');
        // 255 caratteri sono il massimo dello standard: si legge, ma non è di nessuno
        $this->dichiarazioni = ['sub' => str_repeat('a', 255)];
        $this->assertRifiutato($this->passa(), 'non è collegato');
        $this->dichiarazioni = ['sub' => 7];
        $this->assertRifiutato($this->passa(), 'non è valida');
    }

    public function test_entrando_cambia_la_sessione_e_il_servizio_spento_non_si_collega(): void
    {
        $this->collegato();
        $ritorno = $this->ritorno();
        $prima = session()->getId();
        $this->get($ritorno)->assertRedirect('/dashboard');
        $this->assertNotSame($prima, session()->getId());

        config(['services.oidc.client_id' => null]);
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/profilo/oidc/collega')->assertNotFound();
    }
}
