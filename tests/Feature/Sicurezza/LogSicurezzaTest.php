<?php

namespace Tests\Feature\Sicurezza;

use App\Models\Accesso;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Accesso\LogSicurezza;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Mockery\MockInterface;
use Spatie\Honeypot\Events\SpamDetectedEvent;
use Tests\TestCase;

/** Righe per Fail2ban e CrowdSec (#334). */
class LogSicurezzaTest extends TestCase
{
    use RefreshDatabase;

    private const RIGA = '/^\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\] sicurezza\.WARNING: evento=[a-z_]+ guard=[a-z-]+( motivo=[a-z_]+)? ip=[0-9a-f.:]+\s*$/';

    private string $cartella;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        // Mai il log vero di storage/logs
        $this->cartella = sys_get_temp_dir().'/log-sicurezza-'.Str::random(12);
        File::makeDirectory($this->cartella);
        $this->file = $this->cartella.'/sicurezza.log';
        config(['logging.channels.sicurezza.path' => $this->file, 'sicurezza.log' => ['attivo' => true, 'canale' => 'file']]);
        Log::forgetChannel('sicurezza');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cartella);
        parent::tearDown();
    }

    /** @return list<string> le righe scritte, senza data */
    private function righe(): array
    {
        $righe = is_file($this->file) ? (file($this->file, FILE_IGNORE_NEW_LINES) ?: []) : [];
        foreach ($righe as $riga) {
            $this->assertMatchesRegularExpression(self::RIGA, $riga);
        }

        return array_map(fn (string $r): string => trim(Str::after($r, 'WARNING: ')), $righe);
    }

    public function test_spento_di_base_non_scrive_niente(): void
    {
        $this->assertFalse((require base_path('config/sicurezza.php'))['log']['attivo']);
        config(['sicurezza.log.attivo' => false]);

        LogSicurezza::scrivi('login_fallito', 'web');
        LogSicurezza::api('auth_invalid');

        $this->assertFileDoesNotExist($this->file);
    }

    public function test_login_del_pannello_fallito_senza_email_nel_file(): void
    {
        $utente = Utente::factory()->create();

        $this->post('/login', ['email' => $utente->email, 'password' => 'sbagliata'], ['User-Agent' => 'Browser di prova']);

        $this->assertSame(['evento=login_fallito guard=web ip=127.0.0.1'], $this->righe());
        $testo = (string) file_get_contents($this->file);
        $this->assertStringNotContainsString($utente->email, $testo);
        $this->assertStringNotContainsString('Browser di prova', $testo);
    }

    public function test_login_del_socio_fallito_finisce_nel_file_e_nel_registro_accessi(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'email' => 'socia@example.org', 'stato' => 'Attivo', 'password_hash' => bcrypt('Password-giusta-1')]);

        $this->post('/area-soci/login', ['email' => 'socia@example.org', 'password' => 'sbagliata'])->assertSessionHasErrors('email');

        $this->assertSame(['evento=login_fallito guard=socio ip=127.0.0.1'], $this->righe());
        $accesso = Accesso::query()->withoutGlobalScopes()->sole();
        $this->assertSame([Accesso::ESITO_FALLITO, 'socio', $socio->id, $socio->associazione_id, 'socia@example.org'], [$accesso->esito, $accesso->guard, $accesso->autenticabile_id, $accesso->associazione_id, $accesso->email_tentata]);
    }

    public function test_socio_in_due_associazioni_o_sconosciuto_non_si_attribuisce_a_nessuno(): void
    {
        foreach (range(1, 2) as $_) {
            Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'email' => 'doppia@example.org', 'stato' => 'Attivo', 'password_hash' => bcrypt('Password-giusta-1')]);
        }

        $this->post('/area-soci/login', ['email' => 'doppia@example.org', 'password' => 'sbagliata']);
        $this->post('/area-soci/login', ['email' => 'nessuno@example.org', 'password' => 'sbagliata']);

        $this->assertCount(2, $this->righe());
        $this->assertSame([null, null], Accesso::query()->withoutGlobalScopes()->pluck('associazione_id')->all());
    }

    public function test_troppi_tentativi_del_socio_scrivono_il_blocco(): void
    {
        foreach (range(1, 6) as $_) {
            $this->post('/area-soci/login', ['email' => 'nessuno@example.org', 'password' => 'sbagliata']);
        }

        $this->assertSame([...array_fill(0, 5, 'evento=login_fallito guard=socio ip=127.0.0.1'), 'evento=lockout guard=socio ip=127.0.0.1'], $this->righe());
    }

    public function test_un_accesso_riuscito_non_scrive_niente(): void
    {
        Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'email' => 'socia@example.org', 'stato' => 'Attivo', 'password_hash' => bcrypt('Password-giusta-1')]);

        $this->post('/area-soci/login', ['email' => 'socia@example.org', 'password' => 'Password-giusta-1'])->assertSessionHasNoErrors();

        $this->assertAuthenticated('socio');
        $this->assertSame([], $this->righe());
    }

    public function test_codice_errato_honeypot_e_blocco_generico(): void
    {
        event(new TwoFactorAuthenticationFailed(Utente::factory()->create()));
        event(new SpamDetectedEvent(Request::create('/preiscrizione/x', 'POST')));
        event(new Lockout(Request::create('/login', 'POST')));

        $this->assertSame(['evento=two_factor_fallita guard=web ip=127.0.0.1', 'evento=honeypot guard=- ip=127.0.0.1', 'evento=lockout guard=web ip=127.0.0.1'], $this->righe());
    }

    public function test_un_modulo_pubblico_compilato_da_un_programma(): void
    {
        config(['honeypot.enabled' => true, 'honeypot.randomize_name_field_name' => false, 'honeypot.valid_from_timestamp' => false]);
        $associazione = Associazione::factory()->create();

        $this->post('/preiscrizione/'.$associazione->id, [config('honeypot.name_field_name') => 'http://spam.example']);

        $this->assertSame(['evento=honeypot guard=- ip=127.0.0.1'], $this->righe());
    }

    public function test_password_o_codice_errati_prima_di_un_azione_delicata(): void
    {
        $super = Utente::factory()->superAdmin()->create(['password_hash' => bcrypt('Password-di-prova-1'), 'two_factor_secret' => encrypt('segreto'), 'two_factor_confirmed_at' => now()]);
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')->andReturnFalse());

        config(['backup.backup.name' => 'Prova', 'backup.backup.destination.disks' => ['local']]);
        Storage::fake('local');
        Storage::disk('local')->put('Prova/x.zip', 'archivio');

        $this->actingAs($super)->post(route('backup.scarica'), ['file' => 'x.zip', 'password' => 'Password-di-prova-1', 'codice' => '000000'])->assertSessionHasErrors('codice');

        $this->assertSame(['evento=conferma_identita_fallita guard=web ip=127.0.0.1'], $this->righe());
    }

    public function test_password_sbagliata_nella_pagina_di_conferma(): void
    {
        $utente = Utente::factory()->superAdmin()->create(['password_hash' => bcrypt('Password-di-prova-1')]);

        $this->actingAs($utente)->post('/user/confirm-password', ['password' => 'sbagliata'])->assertSessionHasErrors('password');
        $this->assertSame(['evento=conferma_identita_fallita guard=web ip=127.0.0.1'], $this->righe());

        $this->post('/user/confirm-password', ['password' => 'Password-di-prova-1'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->righe());
    }

    public function test_api_si_segnalano_solo_le_credenziali_rifiutate(): void
    {
        $chiave = ApiKey::generaChiave();
        $riga = ApiKey::create(['associazione_id' => Associazione::factory()->create()->id, 'api_key' => $chiave, 'nome' => 'Prova', 'permessi' => ['tessere:read'], 'attiva' => true]);
        $chiama = fn (?string $c) => $this->getJson('/api/v1/soci', $c === null ? [] : ['X-API-Key' => $c]);

        $chiama(null)->assertUnauthorized();
        $chiama($chiave)->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->assertSame([], $this->righe());

        $chiama('inesistente')->assertUnauthorized();
        $riga->update(['scadenza' => now()->subDay()]);
        $chiama($chiave)->assertForbidden();
        $riga->update(['attiva' => false]);
        $chiama($chiave)->assertForbidden();

        $this->assertSame(array_map(fn (string $m) => "evento=api_auth_fallita guard=api motivo={$m} ip=127.0.0.1", ['auth_invalid', 'key_expired', 'key_disabled']), $this->righe());
        $this->assertStringNotContainsString($chiave, (string) file_get_contents($this->file));
    }

    public function test_non_si_puo_inventare_una_riga(): void
    {
        LogSicurezza::scrivi("login_fallito\n[x] sicurezza.WARNING: evento=honeypot", "web ip=1.2.3.4\r\n", 'a b');

        $this->assertCount(1, file($this->file) ?: []);
        $this->assertSame(1, substr_count((string) file_get_contents($this->file), ' ip='));
    }

    public function test_ip_del_visitatore_dietro_il_proxy(): void
    {
        config(['trustedproxy.proxies' => ['172.18.0.2']]);

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])->withHeaders(['X-Forwarded-For' => '2001:db8::7'])
            ->post('/area-soci/login', ['email' => 'nessuno@example.org', 'password' => 'sbagliata']);
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        $this->assertSame(['evento=login_fallito guard=socio ip=2001:db8::7'], $this->righe());
    }

    public function test_livello_basso_dei_log_non_svuota_il_file(): void
    {
        $canali = (require base_path('config/logging.php'))['channels'];

        $this->assertSame('warning', $canali['sicurezza']['level']);
        $this->assertSame('warning', $canali['sicurezza_syslog']['level']);
        $this->assertSame('single', $canali['sicurezza']['driver']);
    }

    public function test_canale_syslog(): void
    {
        config(['sicurezza.log.canale' => 'syslog']);
        Log::shouldReceive('channel')->once()->with('sicurezza_syslog')->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('evento=honeypot guard=- ip=127.0.0.1');

        LogSicurezza::scrivi('honeypot');
    }

    public function test_un_errore_di_scrittura_non_ferma_il_login(): void
    {
        // Una cartella al posto del file: non ci si può scrivere
        File::makeDirectory($this->file);

        $this->post('/area-soci/login', ['email' => 'nessuno@example.org', 'password' => 'sbagliata'])->assertSessionHasErrors('email');
    }

    public function test_un_evento_failed_scrive_una_riga_sola(): void
    {
        Event::dispatch(new Failed('account', null, ['email' => 'x@example.org']));

        $this->assertSame(['evento=login_fallito guard=account ip=127.0.0.1'], $this->righe());
    }

    public function test_la_pulizia_mette_da_parte_e_poi_cancella(): void
    {
        LogSicurezza::scrivi('honeypot');
        $this->artisan('log:pulisci')->expectsOutputToContain('log di sicurezza: niente da fare')->assertSuccessful();
        $this->assertFileExists($this->file);

        $this->travel(8)->days();
        $this->artisan('log:pulisci')->expectsOutputToContain('log di sicurezza: file messo da parte')->assertSuccessful();
        $this->assertFileDoesNotExist($this->file);
        $this->assertFileExists($this->file.'.1');

        touch($this->file.'.1', now()->subDays(8)->getTimestamp());
        $this->artisan('log:pulisci')->assertSuccessful();
        $this->assertFileDoesNotExist($this->file.'.1');
    }

    public function test_la_pulizia_non_tocca_un_file_che_non_riconosce(): void
    {
        file_put_contents($this->file, "contenuto qualsiasi\n");
        $this->travel(30)->days();

        $this->artisan('log:pulisci')->assertSuccessful();

        $this->assertFileExists($this->file);
    }
}
