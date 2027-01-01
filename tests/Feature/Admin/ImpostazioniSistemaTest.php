<?php

namespace Tests\Feature\Admin;

use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Sistema\EnvEditor;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class ImpostazioniSistemaTest extends TestCase
{
    use RefreshDatabase;

    private string $envFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->envFile = storage_path('framework/testing/env-impostazioni-test');
        config(['installer.env_file' => $this->envFile]);
        File::ensureDirectoryExists(dirname($this->envFile));
        file_put_contents($this->envFile, implode("\n", [
            '# Commento da conservare',
            'APP_NAME="Gestione Associazioni"',
            'APP_KEY=base64:chiave-segreta',
            'APP_URL=http://localhost',
            'MAIL_MAILER=log',
            'MAIL_PASSWORD=vecchia-password',
            'VARIABILE_CUSTOM=valore',
        ])."\n");
        File::deleteDirectory(base_path('storage/framework/testing/env-copie'));
    }

    protected function tearDown(): void
    {
        @unlink($this->envFile);
        File::deleteDirectory(base_path('storage/framework/testing/env-copie'));
        parent::tearDown();
    }

    private function superAdmin(): Utente
    {
        return Utente::factory()->superAdmin()->create();
    }

    /** @return array<string, string|null> */
    private function env(): array
    {
        return Dotenv::parse((string) file_get_contents($this->envFile));
    }

    public function test_in_un_container_si_leggono_le_variabili_d_ambiente_senza_i_segreti(): void
    {
        unlink($this->envFile);
        config(['update.immagine' => 'ghcr.io/esempio/gestionale', 'installer.env_file' => '/percorso/che/non/esiste/.env']);
        $prima = getenv('MAIL_HOST');
        putenv('MAIL_HOST=posta.circolo.example');
        putenv('MAIL_PASSWORD=Segreto-Della-Posta-7');

        try {
            $pagina = $this->actingAs($this->superAdmin())->get(route('impostazioni-sistema.index', ['sezione' => 'email']))->assertOk();
            $pagina->assertSee('value="posta.circolo.example"', false)->assertSee('le impostazioni sono variabili d\'ambiente', false)
                ->assertSee('•••••••• impostata')->assertDontSee('Segreto-Della-Posta-7')->assertDontSee('non è scrivibile dal server web');

            // Fuori da un container l'ambiente del server non c'entra
            config(['update.immagine' => null]);
            $this->get(route('impostazioni-sistema.index', ['sezione' => 'email']))->assertOk()
                ->assertDontSee('posta.circolo.example')->assertSee('non è scrivibile dal server web');
        } finally {
            putenv($prima === false ? 'MAIL_HOST' : 'MAIL_HOST='.$prima);
            putenv('MAIL_PASSWORD');
        }
    }

    /** Con i campi spenti il browser manda solo il destinatario, o niente. */
    public function test_in_sola_lettura_le_prove_usano_la_configurazione_in_uso(): void
    {
        unlink($this->envFile);
        config([
            'installer.env_file' => '/percorso/che/non/esiste/.env', 'mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array'],
            'mail.from' => ['address' => 'sede@circolo.example', 'name' => 'Circolo'],
        ]);
        $this->actingAs($this->superAdmin());

        // Quello che arriva nella richiesta non cambia né server né mittente
        $this->post(route('impostazioni-sistema.test-email'), ['test_destinatario' => 'dest@example.com', 'MAIL_MAILER' => 'smtp', 'MAIL_HOST' => 'altrove.example', 'MAIL_FROM_ADDRESS' => 'altro@example.com'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Email di prova inviata a dest@example.com.');
        $this->post(route('impostazioni-sistema.test-email'), [])->assertSessionHasErrors('test_destinatario');

        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'password' => 'Segreto-Della-Posta-7']]);
        $this->post(route('impostazioni-sistema.test-email'), ['test_destinatario' => 'dest@example.com'])
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'Invio di prova fallito') && ! str_contains($m, 'Segreto-Della-Posta-7'));

        // Si prova il server in uso, non quello scritto nella richiesta
        config(['database.connections.'.config('database.default').'.host' => 'in-uso.invalid']);
        $this->post(route('impostazioni-sistema.test-database'), ['DB_HOST' => 'altrove.example'])
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'in-uso.invalid'));
    }

    public function test_le_prove_non_toccano_le_copie_vere_del_file_env(): void
    {
        $vera = storage_path('app/private/env-backups');
        $this->assertSame('storage/framework/testing/env-copie', app(EnvEditor::class)->backupDirectory());
        // Ogni salvataggio cancella le copie più vecchie: anche quello deve restare fuori dalla cartella vera
        $prima = File::isDirectory($vera) ? count(File::files($vera)) : null;
        app(EnvEditor::class)->write(['APP_NAME' => 'Altro']);
        $this->assertSame(1, app(EnvEditor::class)->backupCount());
        $this->assertSame($prima, File::isDirectory($vera) ? count(File::files($vera)) : null);

        // In produzione la variabile non c'è
        config(['installer.env_backups' => null]);
        $this->assertSame($vera, app(EnvEditor::class)->backupDirectory());
        config(['installer.env_backups' => 'storage/framework/testing/env-copie']);
        foreach (File::allFiles(base_path('tests')) as $file) {
            $this->assertDoesNotMatchRegularExpression("/(delete|clean)Directory\\(storage_path\\('app\\/private/", $file->getContents(), $file->getRelativePathname());
        }
    }

    public function test_solo_il_super_admin_accede(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);

        $this->actingAs($admin)->get('/impostazioni-sistema')->assertForbidden();
        $this->actingAs($admin)->put('/impostazioni-sistema/generale', ['APP_NAME' => 'X'])->assertForbidden();
        $this->post('/logout');
        $this->get('/impostazioni-sistema')->assertRedirect('/login');
    }

    public function test_tutte_le_sezioni_si_aprono(): void
    {
        $this->actingAs($this->superAdmin());

        foreach (['generale' => 'URL pubblico', 'email' => 'Host SMTP', 'sicurezza' => 'Robustezza minima', 'database' => 'Nome database', 'backup' => 'Token GitHub', 'sistema' => 'VARIABILE_CUSTOM'] as $sezione => $testo) {
            $this->get('/impostazioni-sistema/'.$sezione)->assertOk()->assertSee($testo);
        }
        // I valori segreti non vengono mai mostrati
        $this->get('/impostazioni-sistema/email')->assertDontSee('vecchia-password');
        $this->get('/impostazioni-sistema/sistema')->assertDontSee('chiave-segreta');
    }

    public function test_salvataggio_generale_preserva_il_resto_e_crea_backup(): void
    {
        $this->actingAs($this->superAdmin())
            ->put('/impostazioni-sistema/generale', [
                'password' => 'password',
                'APP_NAME' => 'Il Mio Gestionale',
                'APP_URL' => 'https://gestionale.example.com/',
                'APP_ENV' => 'production',
                'APP_DEBUG' => '0',
                'APP_LOCALE' => 'it',
                'LOG_LEVEL' => 'warning',
            ])
            ->assertRedirect(route('impostazioni-sistema.index', ['sezione' => 'generale']))
            ->assertSessionHas('success');

        $env = $this->env();
        $this->assertSame('Il Mio Gestionale', $env['APP_NAME']);
        $this->assertSame('https://gestionale.example.com', $env['APP_URL']);
        $this->assertSame('false', $env['APP_DEBUG']);
        $this->assertSame('base64:chiave-segreta', $env['APP_KEY']);
        $this->assertSame('valore', $env['VARIABILE_CUSTOM']);
        $this->assertStringContainsString('# Commento da conservare', (string) file_get_contents($this->envFile));
        $this->assertSame(1, app(EnvEditor::class)->backupCount());
    }

    public function test_senza_un_livello_di_log_in_produzione_si_propone_e_si_usa_warning(): void
    {
        // Il file di prova non ha LOG_LEVEL
        $this->assertArrayNotHasKey('LOG_LEVEL', $this->env());
        $pagina = (string) $this->actingAs($this->superAdmin())->get('/impostazioni-sistema/generale')->assertOk()->assertSee('rimetti «warning»')->getContent();
        $this->assertMatchesRegularExpression('/<option value="warning"\s+selected/', $pagina);

        $scrivi = function (string $nome, ?string $valore): void {
            unset($_ENV[$nome], $_SERVER[$nome]);
            putenv($nome);
            if ($valore !== null) {
                $_ENV[$nome] = $_SERVER[$nome] = $valore;
                putenv($nome.'='.$valore);
            }
        };
        $prima = ['LOG_LEVEL' => env('LOG_LEVEL'), 'APP_ENV' => env('APP_ENV')];
        $livello = function (?string $scelto, string $ambiente) use ($scrivi): array {
            $scrivi('LOG_LEVEL', $scelto);
            $scrivi('APP_ENV', $ambiente);
            $canali = (require config_path('logging.php'))['channels'];

            return [$canali['single']['level'], $canali['daily']['level'], $canali['stderr']['level']];
        };
        try {
            $this->assertSame(['warning', 'warning', 'warning'], $livello(null, 'production'));
            $this->assertSame(['debug', 'debug', 'debug'], $livello(null, 'local'));
            // Quello scelto vale sempre
            $this->assertSame(['error', 'error', 'error'], $livello('error', 'local'));
            $this->assertSame(['debug', 'debug', 'debug'], $livello('debug', 'production'));
        } finally {
            foreach ($prima as $nome => $valore) {
                $scrivi($nome, $valore);
            }
        }
    }

    public function test_validazione_rifiuta_valori_non_validi(): void
    {
        $this->actingAs($this->superAdmin())
            ->put('/impostazioni-sistema/generale', [
                'password' => 'password',
                'APP_NAME' => 'X', 'APP_URL' => 'ftp://nope', 'APP_ENV' => 'hacker', 'APP_LOCALE' => 'it', 'LOG_LEVEL' => 'debug',
            ])
            ->assertSessionHasErrors(['APP_URL', 'APP_ENV']);

        $this->assertSame('http://localhost', $this->env()['APP_URL']);
    }

    public function test_password_smtp_vuota_resta_invariata_e_valori_speciali_sopravvivono(): void
    {
        $dati = [
            'password' => 'password', 'MAIL_MAILER' => 'smtp', 'MAIL_HOST' => 'smtp.example.com', 'MAIL_PORT' => '587', 'MAIL_SCHEME' => '',
            'MAIL_USERNAME' => 'utente@example.com', 'MAIL_PASSWORD' => '', 'MAIL_FROM_ADDRESS' => 'noreply@example.com',
            'MAIL_FROM_NAME' => "Associazione L'Ulivo #1",
        ];
        $this->actingAs($this->superAdmin());

        $this->put('/impostazioni-sistema/email', $dati)->assertSessionHas('success');
        $this->assertSame('vecchia-password', $this->env()['MAIL_PASSWORD']);
        $this->assertSame("Associazione L'Ulivo #1", $this->env()['MAIL_FROM_NAME']);

        $this->put('/impostazioni-sistema/email', ['MAIL_PASSWORD' => 'p@ss "con" $spazi e #'] + $dati)->assertSessionHas('success');
        $this->assertSame('p@ss "con" $spazi e #', $this->env()['MAIL_PASSWORD']);

        $this->put('/impostazioni-sistema/email', ['MAIL_PASSWORD_rimuovi' => '1'] + $dati)->assertSessionHas('success');
        $this->assertSame('', $this->env()['MAIL_PASSWORD']);
    }

    public function test_email_di_prova_con_mailer_log(): void
    {
        $this->actingAs($this->superAdmin())
            ->put('/impostazioni-sistema/email/test', [
                'MAIL_MAILER' => 'log', 'MAIL_HOST' => '', 'MAIL_PORT' => '587', 'MAIL_SCHEME' => '',
                'MAIL_FROM_ADDRESS' => 'noreply@example.com', 'MAIL_FROM_NAME' => 'Test', 'test_destinatario' => 'dest@example.com',
            ])
            ->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'non parte davvero') && str_contains($m, 'livello di log è «debug»'));

        // Il test non salva nulla
        $this->assertSame('log', $this->env()['MAIL_MAILER']);
        $this->assertArrayNotHasKey('MAIL_FROM_ADDRESS', $this->env());
    }

    public function test_database_non_valido_non_viene_salvato(): void
    {
        $this->actingAs($this->superAdmin())
            ->put('/impostazioni-sistema/database', [
                'password' => 'password',
                'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_DATABASE' => 'inesistente', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => 'x',
            ])
            ->assertSessionHas('error');

        $this->assertArrayNotHasKey('DB_DATABASE', $this->env());
    }

    public function test_sicurezza_aggiorna_soglie_usate_dall_app(): void
    {
        $this->actingAs($this->superAdmin())
            ->put('/impostazioni-sistema/sicurezza', [
                'password' => 'password',
                'AUTH_LOGIN_ATTEMPTS' => '10', 'AUTH_LOCKOUT_MINUTES' => '15', 'AUTH_REMEMBER_DAYS' => '14', 'AUTH_RESET_MINUTES' => '30',
                'ZXCVBN_MIN_SCORE' => '4', 'SESSION_LIFETIME' => '60', 'SESSION_ENCRYPT' => '1',
                'HONEYPOT_ENABLED' => '1', 'CSP_ENABLED' => '1', 'ACTIVITYLOG_ENABLED' => '0',
            ])
            ->assertSessionHas('success');

        $env = $this->env();
        $this->assertSame('14', $env['AUTH_REMEMBER_DAYS']);
        $this->assertSame('15', $env['AUTH_LOCKOUT_MINUTES']);
        $this->assertSame('4', $env['ZXCVBN_MIN_SCORE']);
        $this->assertSame('true', $env['SESSION_ENCRYPT']);
        $this->assertSame('false', $env['ACTIVITYLOG_ENABLED']);
        $this->assertSame('false', $env['SESSION_EXPIRE_ON_CLOSE']);
    }

    public function test_ricordami_si_spegne_con_zero_e_la_sessione_puo_finire_con_il_browser(): void
    {
        $dati = [
            'password' => 'password', 'AUTH_LOGIN_ATTEMPTS' => '5', 'AUTH_LOCKOUT_MINUTES' => '1', 'AUTH_RESET_MINUTES' => '60',
            'ZXCVBN_MIN_SCORE' => '3', 'SESSION_LIFETIME' => '30', 'SESSION_EXPIRE_ON_CLOSE' => '1', 'HONEYPOT_ENABLED' => '1', 'CSP_ENABLED' => '1', 'ACTIVITYLOG_ENABLED' => '1',
        ];
        $this->actingAs($this->superAdmin())->get('/impostazioni-sistema/sicurezza')->assertOk()->assertSee('Chiudi la sessione alla chiusura del browser');
        $this->put('/impostazioni-sistema/sicurezza', ['AUTH_REMEMBER_DAYS' => '-1'] + $dati)->assertSessionHasErrors('AUTH_REMEMBER_DAYS');
        $this->put('/impostazioni-sistema/sicurezza', ['AUTH_REMEMBER_DAYS' => '0'] + $dati)->assertSessionHas('success');
        $this->assertSame(['0', 'true', '30'], [$this->env()['AUTH_REMEMBER_DAYS'], $this->env()['SESSION_EXPIRE_ON_CLOSE'], $this->env()['SESSION_LIFETIME']]);
    }

    public function test_se_il_file_env_non_si_scrive_lo_dice_e_non_rimanda_i_segreti(): void
    {
        $this->mock(EnvEditor::class, function (MockInterface $m): void {
            $m->shouldReceive('read')->andReturn([]);
            $m->shouldReceive('write')->once()->andThrow(new RuntimeException('Il file .env non è scrivibile.'));
        });
        $this->actingAs($this->superAdmin())->from('/impostazioni-sistema/google')
            ->put('/impostazioni-sistema/google', ['GOOGLE_LOGIN_CLIENT_ID' => 'prova.apps', 'GOOGLE_LOGIN_CLIENT_SECRET' => 'molto-segreto', 'GOOGLE_LOGIN_DOMAINS' => 'faro.it', 'password' => 'password'])
            ->assertRedirect('/impostazioni-sistema/google')->assertSessionHas('error', 'Il file .env non è scrivibile.')->assertSessionHasInput('GOOGLE_LOGIN_CLIENT_ID', 'prova.apps')->assertSessionMissing('success');
        $this->assertStringNotContainsString('molto-segreto', (string) json_encode(session()->all()));
    }

    public function test_avvisi_di_configurazione(): void
    {
        $this->actingAs($this->superAdmin());
        $avvisi = ['La modalità debug è attiva in produzione', 'Le email non vengono inviate', 'I backup non sono cifrati', 'APP_URL non usa HTTPS'];
        config(['app.debug' => false, 'mail.default' => 'smtp', 'backup.backup.password' => 'x', 'app.url' => 'https://g.example.com']);
        $pagina = $this->get('/impostazioni-sistema/generale')->assertOk();
        array_map(fn (string $a) => $pagina->assertDontSee($a), $avvisi);

        // Il debug e l'indirizzo senza https contano solo in produzione
        config(['app.debug' => true, 'mail.default' => 'log', 'backup.backup.password' => '', 'app.url' => 'http://g.example.com']);
        $this->get('/impostazioni-sistema/generale')->assertOk()->assertDontSee($avvisi[0])->assertSee($avvisi[1])->assertSee($avvisi[2])->assertDontSee($avvisi[3]);
        // Fuori dalle prove l'installer scriverebbe il suo lock nella cartella vera
        config(['installer.enabled' => false]);
        $this->app['env'] = 'production';
        $pagina = $this->get('/impostazioni-sistema/generale')->assertOk();
        array_map(fn (string $a) => $pagina->assertSee($a), $avvisi);
    }
}
