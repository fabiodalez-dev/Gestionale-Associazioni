<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\EnsureUtenteAttivo;
use App\Models\Associazione;
use App\Models\SessioneStaff;
use App\Models\Utente;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\UscitaDalProvider;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Il provider OpenID Connect avvisa che una persona è uscita (#322). */
class UscitaDalProviderTest extends TestCase
{
    use ProviderOidcFinto, RefreshDatabase;

    private const EVENTO = 'http://schemas.openid.net/event/backchannel-logout';

    private Utente $utente;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->accendiOidc();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => Associazione::factory()->create()->id, 'email' => 'ada@faro.it']);
        app(AccessoOidc::class)->collega($this->utente, self::SUB, 'ada@faro.it');
    }

    /** @param  array<string, mixed>  $sopra */
    private function avviso(array $sopra = []): string
    {
        return $this->firma($sopra + ['nonce' => null, 'iat' => time(), 'exp' => time() + 120, 'jti' => (string) Str::uuid(), 'events' => [self::EVENTO => (object) []]]);
    }

    /** @return TestResponse<Response> */
    private function manda(mixed $token): TestResponse
    {
        return $this->post('/accesso/oidc/uscita', ['logout_token' => $token]);
    }

    private function entraConSso(?string $sid): SessioneStaff
    {
        $this->dichiarazioni = $sid === null ? [] : ['sid' => $sid];
        $this->get($this->ritornoOidc($this->get('/accesso/oidc')))->assertRedirect('/dashboard');
        $this->dichiarazioni = [];

        return SessioneStaff::query()->di($this->utente)->aperte()->latest('ultimo_uso_at')->firstOrFail();
    }

    /** @param  array<string, mixed>  $dati */
    private function riga(array $dati = [], ?Utente $utente = null): SessioneStaff
    {
        return SessioneStaff::create($dati + ['utente_id' => ($utente ?? $this->utente)->id, 'dispositivo' => Str::random(64), 'descrizione' => 'Firefox su Linux', 'ultimo_uso_at' => now()]);
    }

    public function test_chi_esce_dal_provider_esce_anche_dal_pannello(): void
    {
        $riga = $this->entraConSso('sessione-A');
        $this->assertSame([self::ISSUER, 'sessione-A'], [$riga->oidc_issuer, $riga->oidc_sid]);
        $this->get('/profilo')->assertOk();
        $altrove = $this->riga(['oidc_issuer' => self::ISSUER, 'oidc_sid' => 'sessione-B']);
        $this->utente->createToken('integrazione');

        $risposta = $this->manda($this->avviso(['sid' => 'sessione-A']))->assertOk();
        $this->assertStringContainsString('no-store', (string) $risposta->headers->get('Cache-Control'));

        $this->get('/profilo')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertStringContainsString('dal servizio con cui eri entrato', session('errors')->first('email'));
        $this->assertGuest('web');
        $this->assertNull($altrove->refresh()->chiusa_il);
        $this->assertSame(1, $this->utente->tokens()->count());
        $this->assertSame(1, Activity::query()->where('log_name', 'sicurezza')->where('description', 'Accesso chiuso da Faro ID')->where('subject_id', $this->utente->id)->count());

        // Rientrando dallo stesso browser la riga è nuova: la vecchia resta chiusa
        $this->assertNotSame($riga->id, $this->entraConSso('sessione-C')->id);
        $this->get('/profilo')->assertOk();
    }

    public function test_un_sid_gia_chiuso_non_tocca_le_altre_sessioni(): void
    {
        $this->riga(['oidc_issuer' => self::ISSUER, 'oidc_sid' => 'vecchia', 'chiusa_il' => now()->subHour()]);
        $aperta = $this->riga(['oidc_issuer' => self::ISSUER]);

        $this->manda($this->avviso(['sid' => 'vecchia']))->assertOk();
        $this->assertNull($aperta->refresh()->chiusa_il);
        $this->assertSame(0, Activity::query()->where('description', 'Accesso chiuso da Faro ID')->count());
    }

    public function test_un_sid_sconosciuto_chiude_solo_le_sessioni_del_provider_che_non_ne_hanno_uno(): void
    {
        $senza = $this->riga(['oidc_issuer' => self::ISSUER]);
        $altroSid = $this->riga(['oidc_issuer' => self::ISSUER, 'oidc_sid' => 'x']);
        $password = $this->riga(['ricordami' => true]);
        $altroProvider = $this->riga(['oidc_issuer' => 'https://vecchio.faro.it']);
        $ricordami = $this->utente->fresh()->remember_token;

        // Maiuscole diverse e lo stesso sid di un altro provider non sono quella sessione
        $this->riga(['oidc_issuer' => 'https://vecchio.faro.it', 'oidc_sid' => 'Nuova']);
        $this->riga(['oidc_issuer' => self::ISSUER, 'oidc_sid' => 'NUOVA']);
        $this->manda($this->avviso(['sid' => 'Nuova']))->assertOk();

        $this->assertNotNull($senza->refresh()->chiusa_il);
        $this->assertSame([null, null, null], [$altroSid->refresh()->chiusa_il, $password->refresh()->chiusa_il, $altroProvider->refresh()->chiusa_il]);
        $this->assertSame(1, SessioneStaff::query()->whereNotNull('chiusa_il')->count());
        $this->assertSame($ricordami, $this->utente->fresh()->remember_token);

        // Senza «sub» non si sa di chi sia: niente da chiudere, ma l'avviso è valido
        $this->manda($this->avviso(['sid' => 'mai vista', 'sub' => null]))->assertOk();
        $this->assertSame(1, SessioneStaff::query()->whereNotNull('chiusa_il')->count());
    }

    public function test_con_il_solo_sub_si_chiude_tutto_anche_il_ricordami(): void
    {
        $collega = Utente::factory()->operatore()->create(['associazione_id' => $this->utente->associazione_id]);
        $sua = $this->riga(utente: $collega);
        $righe = [$this->riga(['ricordami' => true]), $this->riga(['oidc_issuer' => self::ISSUER, 'oidc_sid' => 'x'])];
        $this->utente->forceFill(['remember_token' => 'prima'])->save();

        $this->assertSame(2, app(UscitaDalProvider::class)->chiudi($this->avviso()));
        foreach ($righe as $riga) {
            $this->assertNotNull($riga->refresh()->chiusa_il);
            $this->assertFalse($riga->ricordami);
        }
        $this->assertNotSame('prima', $this->utente->fresh()->remember_token);
        $this->assertNull($sua->refresh()->chiusa_il);

        // Chi non è collegato (anche solo per una maiuscola) non c'entra
        $aperta = $this->riga();
        $this->manda($this->avviso(['sub' => strtoupper(self::SUB)]))->assertOk();
        $this->assertNull($aperta->refresh()->chiusa_il);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function nonValidi(): array
    {
        return [
            'un ID token' => [['nonce' => 'n-1']],
            'senza evento' => [['events' => null]],
            'altro evento' => [['events' => ['http://schemas.openid.net/event/altro' => (object) []]]],
            'evento che non è un oggetto' => [['events' => [self::EVENTO => 'si']]],
            'altro issuer' => [['iss' => 'https://sso.faro.it/altro/']],
            'altro client' => [['aud' => 'altra-app']],
            'senza jti' => [['jti' => null]],
            'jti che non è testo' => [['jti' => 12]],
            'vecchio' => [['iat' => time() - 900]],
            'scaduto' => [['iat' => time() - 200, 'exp' => time() - 120]],
            'senza scadenza' => [['exp' => null]],
            'senza data' => [['iat' => null]],
            'né sub né sid' => [['sub' => null]],
            'sid illeggibile, che non deve valere «tutte»' => [['sid' => ['x']]],
            'sid vuoto' => [['sid' => '']],
        ];
    }

    /** @param  array<string, mixed>  $sopra */
    #[DataProvider('nonValidi')]
    public function test_un_avviso_non_valido_non_chiude_niente(array $sopra): void
    {
        $riga = $this->riga(['oidc_issuer' => self::ISSUER]);
        $this->manda($this->avviso($sopra))->assertStatus(400)->assertHeader('Cache-Control');
        $this->assertNull($riga->refresh()->chiusa_il);
    }

    public function test_firme_sbagliate_e_richieste_senza_token(): void
    {
        $riga = $this->riga();
        $dati = ['iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => self::SUB, 'iat' => time(), 'exp' => time() + 60, 'jti' => 'j', 'events' => [self::EVENTO => (object) []]];
        $casi = [
            $this->firma($dati + ['nonce' => null], 'k2', 'RS256', 'k1'),
            JWT::encode($dati, self::pubblica()['n'], 'HS256', 'k1'),
            JWT::urlsafeB64Encode('{"alg":"none"}').'.'.JWT::urlsafeB64Encode((string) json_encode($dati)).'.',
            'non un token', '', null, ['x'], str_repeat('a', 20000),
        ];
        foreach ($casi as $token) {
            $this->manda($token)->assertStatus(400);
        }
        $this->get('/accesso/oidc/uscita?logout_token='.$this->avviso())->assertStatus(405);
        $this->post('/accesso/oidc/uscita?logout_token='.$this->avviso())->assertStatus(400);
        $this->assertNull($riga->refresh()->chiusa_il);
    }

    public function test_piu_destinatari_e_evento_vuoto_scritto_come_elenco(): void
    {
        $riga = $this->riga();
        // Qui «azp» non serve, al contrario dell'ID token
        $this->manda($this->avviso(['aud' => ['altra-app', self::CLIENT], 'events' => [self::EVENTO => []]]))->assertOk();
        $this->assertNotNull($riga->refresh()->chiusa_il);
    }

    public function test_lo_stesso_avviso_vale_una_volta_ma_si_puo_ripetere_dopo_un_errore(): void
    {
        $avviso = $this->avviso();
        $riga = $this->riga();
        $rotto = true;
        SessioneStaff::getConnectionResolver()->connection()->beforeExecuting(function (string $sql) use (&$rotto): void {
            if ($rotto && str_starts_with(strtolower($sql), 'update') && str_contains($sql, 'sessioni_staff')) {
                throw new RuntimeException('database fermo');
            }
        });
        $this->manda($avviso)->assertStatus(400);
        $this->assertNull($riga->refresh()->chiusa_il);

        $rotto = false;
        $this->manda($avviso)->assertOk();
        $this->assertNotNull($riga->refresh()->chiusa_il);

        // Rimandato da qualcuno: chi è rientrato nel frattempo resta dentro
        $nuova = $this->riga();
        $this->manda($avviso)->assertOk();
        $this->assertNull($nuova->refresh()->chiusa_il);
    }

    public function test_con_la_verifica_in_due_passaggi_il_sid_arriva_alla_riga(): void
    {
        $chiave = (new Google2FA)->generateSecretKey();
        $this->utente->forceFill(['two_factor_secret' => encrypt($chiave), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
        $this->dichiarazioni = ['sid' => 'con-2fa'];
        $this->get($this->ritornoOidc($this->get('/accesso/oidc')))->assertRedirect(route('two-factor.login'));
        $this->assertSame(0, SessioneStaff::query()->count());
        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($chiave)]);
        $this->assertSame('con-2fa', SessioneStaff::query()->sole()->oidc_sid);
    }

    public function test_rientrando_il_sid_si_sostituisce_o_si_toglie(): void
    {
        $riga = $this->riga();
        // La riga aperta dallo stesso browser viene riusata
        $browser = function () use ($riga): void {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $token = str_repeat('b', 64);
            $riga->forceFill(['dispositivo' => hash('sha256', $token)])->save();
            $this->withCookie('dispositivo_staff', $token);
        };
        $browser();
        $this->assertSame($riga->id, $this->entraConSso('uno')->id);
        $browser();
        $this->assertSame('due', $this->entraConSso('due')->oidc_sid);
        $browser();
        $senzaSid = $this->entraConSso(null);
        $this->assertSame([self::ISSUER, null], [$senzaSid->oidc_issuer, $senzaSid->oidc_sid]);
        $browser();
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertSame([$riga->id, null, null], [$riga->refresh()->id, $riga->oidc_issuer, $riga->oidc_sid]);
        $this->assertSame(1, SessioneStaff::query()->count());
    }

    public function test_un_accesso_lasciato_a_meta_non_segna_quello_con_la_password(): void
    {
        $chiave = (new Google2FA)->generateSecretKey();
        $this->utente->forceFill(['two_factor_secret' => encrypt($chiave), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
        $this->dichiarazioni = ['sid' => 'a-meta'];
        $this->get($this->ritornoOidc($this->get('/accesso/oidc')));
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password'])->assertRedirect(route('two-factor.login'));
        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($chiave)]);
        $this->assertNull(SessioneStaff::query()->sole()->oidc_sid);
    }

    public function test_collegando_l_account_dal_profilo_la_sessione_segue_il_provider(): void
    {
        app(AccessoOidc::class)->scollega($this->utente);
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'password']);
        $this->assertNull(SessioneStaff::query()->sole()->oidc_issuer);
        $this->post(route('password.confirm.store'), ['password' => 'password']);
        $this->dichiarazioni = ['sid' => 'dal-profilo'];
        $this->get($this->ritornoOidc($this->get('/profilo/oidc/collega')))->assertRedirect('/profilo');
        $this->assertSame('dal-profilo', SessioneStaff::query()->sole()->oidc_sid);

        // Un «sid» che non è testo non si salva
        $this->dichiarazioni = ['sid' => ['x']];
        $this->get($this->ritornoOidc($this->get('/profilo/oidc/collega')))->assertRedirect('/profilo');
        $this->assertNull(SessioneStaff::query()->sole()->oidc_sid);
    }

    public function test_spento_non_risponde_e_la_rotta_non_usa_la_sessione(): void
    {
        $middleware = app('router')->gatherRouteMiddleware(Route::getRoutes()->getByName('oidc.uscita'));
        $this->assertSame([], array_values(array_intersect($middleware, [StartSession::class, PreventRequestForgery::class, EnsureUtenteAttivo::class])));
        $this->assertNotEmpty(array_filter($middleware, fn (string $m): bool => str_contains($m, 'oidc-uscita')));
        $this->assertSame([], $this->manda('x')->headers->getCookies());

        config(['services.oidc.issuer' => null]);
        Http::assertNothingSent();
        $this->manda($this->avviso())->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_l_indirizzo_da_registrare_e_nelle_impostazioni(): void
    {
        $super = Utente::factory()->superAdmin()->create();
        $this->actingAs($super)->withSession(['auth.password_confirmed_at' => time()])
            ->get('/impostazioni-sistema/oidc')->assertOk()->assertSee(route('oidc.uscita'));
    }
}
