<?php

namespace Tests\Feature\Installer;

use App\Models\Utente;
use App\Services\Installer\InstallerService;
use App\Services\Sistema\StatoCron;
use Database\Seeders\RolesSeeder;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class InstallerTest extends TestCase
{
    use RefreshDatabase;

    private string $lockFile;

    private string $inCorsoFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lockFile = sys_get_temp_dir().'/installer_test_'.uniqid().'.lock';
        $this->inCorsoFile = sys_get_temp_dir().'/installer_test_'.uniqid().'.in-corso';
        config([
            'installer.enforce_in_tests' => true,
            'installer.lock_file' => $this->lockFile,
            'installer.in_progress_file' => $this->inCorsoFile,
        ]);

        // La pagina di benvenuto prova la riscrittura degli URL chiamando il
        // sito: mai richieste vere dai test
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 200)]);

        // Il .env di prova (INSTALLER_ENV_FILE in phpunit.xml) deve esistere:
        // altrimenti il middleware lo crea al primo passaggio e risponde con
        // un redirect alla stessa pagina, e il primo test della suite su una
        // macchina pulita fallirebbe. Qui serve un file già presente.
        $env = (string) config('installer.env_file');
        if (! file_exists($env)) {
            File::ensureDirectoryExists(dirname($env));
            File::copy(base_path('.env.example'), $env);
        }
    }

    protected function tearDown(): void
    {
        // Rimuove solo i file creati da questo test nella dir temporanea
        foreach ([$this->lockFile, $this->inCorsoFile] as $file) {
            if (str_starts_with($file, sys_get_temp_dir().'/installer_test_')) {
                File::delete($file);
            }
        }

        parent::tearDown();
    }

    /** Dati validi dello step admin */
    private function datiAdmin(array $extra = []): array
    {
        return $extra + [
            'associazione_nome' => 'APS Demo',
            'associazione_email' => 'info@apsdemo.it',
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario@apsdemo.it',
            'password' => 'SuperSegreta123',
            'password_confirmation' => 'SuperSegreta123',
        ];
    }

    public function test_app_non_installata_redirige_tutte_le_rotte_a_install(): void
    {
        $this->get('/login')->assertRedirect('/install');
        $this->get('/dashboard')->assertRedirect('/install');
    }

    public function test_primo_avvio_senza_env_lo_crea_da_env_example_con_la_chiave(): void
    {
        $cartella = sys_get_temp_dir().'/installer_test_'.uniqid();
        mkdir($cartella);
        $env = $cartella.'/.env';
        config(['installer.env_file' => $env, 'app.key' => '']);

        try {
            // Primo passaggio: crea il .env e ricomincia la richiesta
            $this->get('/install')->assertRedirect();
            $this->get('/install')->assertOk();

            $this->assertFileExists($env);
            $contenuto = (string) file_get_contents($env);
            $this->assertStringContainsString('DB_CONNECTION=mysql', $contenuto, 'Parte da .env.example');
            // EnvEditor quota con l'apice singolo (nessuna interpolazione)
            $this->assertMatchesRegularExpression('/^APP_KEY=["\']?base64:[A-Za-z0-9+\/=]+["\']?$/m', $contenuto);
            // Creato dal wizard = sito in produzione, non la copia di sviluppo
            $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $contenuto);
            $this->assertMatchesRegularExpression('/^APP_DEBUG=false$/m', $contenuto);
            $this->assertMatchesRegularExpression('/^LOG_LEVEL=warning$/m', $contenuto);
            $this->assertStringStartsWith('base64:', (string) config('app.key'), 'La chiave vale già in questa richiesta');
        } finally {
            File::deleteDirectory($cartella);
        }
    }

    public function test_primo_avvio_senza_env_redirige_alla_stessa_pagina_dopo_averlo_creato(): void
    {
        $cartella = sys_get_temp_dir().'/installer_test_'.uniqid();
        mkdir($cartella);
        config(['installer.env_file' => $cartella.'/.env']);

        try {
            $this->get('/install/database?x=1')->assertRedirectContains('/install/database?x=1');
            $this->assertFileExists($cartella.'/.env');
            // Al secondo passaggio il .env c'è: la pagina si apre
            $this->get('/install/database')->assertOk();
        } finally {
            File::deleteDirectory($cartella);
        }
    }

    public function test_schema_installato_da_un_altro_browser_blocca_gli_step_successivi(): void
    {
        $this->seed(RolesSeeder::class); // schema pronto (migrations + utenti), nessun admin
        $token = app(InstallerService::class)->segnaWizardInCorso();

        // Altro browser: niente admin né database, solo la pagina requisiti;
        // il resto porta alla diagnosi, che spiega il blocco
        $diagnosi = route('installer.diagnosi', ['motivo' => 'altro-browser']);
        $this->get('/install')->assertOk();
        $this->get('/install/admin')->assertRedirect($diagnosi);
        $this->post('/install/admin', ['nome' => 'x'])->assertRedirect($diagnosi);
        $this->get('/install/database')->assertRedirect($diagnosi);
        $this->assertSame(0, Utente::query()->count());

        // Browser giusto: prosegue
        $this->withUnencryptedCookie('installer_token', $token)->get('/install/admin')->assertOk();

        // Marcatore scaduto: prima lo step admin si riapriva a chiunque
        // (schema pronto, nessun super admin: il primo che passa diventa
        // amministratore). Ora il marcatore resta una rivendicazione finché
        // esiste: scade solo il token del browser, e la via d'uscita è
        // quella indicata dalla diagnosi, eliminare il file in-corso
        touch($this->inCorsoFile, time() - 3 * 3600);
        $this->get('/install/admin')->assertRedirect($diagnosi);
        $this->get($diagnosi)->assertOk()->assertSee(basename($this->inCorsoFile))->assertSee('scaduto');
        $this->post('/install/admin', ['nome' => 'x'])->assertRedirect($diagnosi);
        $this->withUnencryptedCookie('installer_token', $token)->get('/install/admin')->assertRedirect($diagnosi);
        $this->assertTrue(app(InstallerService::class)->wizardRivendicato());
        $this->assertFalse(app(InstallerService::class)->wizardInCorso($token));

        File::delete($this->inCorsoFile);
        $this->get('/install/admin')->assertOk();
    }

    public function test_wizard_rivendicato_da_un_altro_browser_porta_alla_diagnosi(): void
    {
        $this->seed(RolesSeeder::class);
        app(InstallerService::class)->segnaWizardInCorso();

        $risposta = $this->followingRedirects()->get('/install/admin');

        $risposta->assertOk()
            ->assertSee('<h2>Diagnosi dell', false)
            ->assertSee('avviso-altro-browser', false)
            ->assertSee('data-controllo="marcatore" data-stato="attenzione"', false);
    }

    public function test_diagnosi_raggiungibile_solo_senza_lock(): void
    {
        $this->get('/install/diagnosi')->assertOk()->assertSee('data-controllo="lock" data-stato="ok"', false);

        file_put_contents($this->lockFile, 'test');
        $this->get('/install/diagnosi')->assertRedirect('/login');

        // Anche aggirando il middleware il controller rifiuta
        config(['installer.enforce_in_tests' => false]);
        $this->get('/install/diagnosi')->assertNotFound();
    }

    public function test_diagnosi_con_lock_mancante_e_super_admin_presente_riscrive_il_lock(): void
    {
        $this->seed(RolesSeeder::class);
        Utente::factory()->superAdmin()->create();

        // La diagnosi non vede mai questo stato: il middleware chiude prima
        $this->get('/install/diagnosi')->assertRedirect('/login');
        $this->assertFileExists($this->lockFile);
    }

    public function test_diagnosi_non_mostra_password_ne_percorsi_assoluti(): void
    {
        $env = sys_get_temp_dir().'/installer_test_'.uniqid().'.env';
        file_put_contents($env, "APP_KEY=base64:prova\nDB_CONNECTION=mysql\nDB_HOST=db.interno.example\nDB_DATABASE=gestionale_prod\nDB_USERNAME=utente_prod\nDB_PASSWORD=Password-Che-Non-Si-Vede-9\n");
        config(['installer.env_file' => $env]);
        $this->beforeApplicationDestroyed(fn () => File::delete($env));
        $this->seed(RolesSeeder::class);
        app(InstallerService::class)->segnaWizardInCorso();
        touch($this->inCorsoFile, time() - 3 * 3600);

        $html = (string) $this->get('/install/diagnosi')->assertOk()->getContent();

        foreach (['Password-Che-Non-Si-Vede-9', 'db.interno.example', 'gestionale_prod', 'utente_prod', base_path(), sys_get_temp_dir()] as $segreto) {
            $this->assertStringNotContainsString($segreto, $html);
        }
        $this->assertStringContainsString(basename($this->inCorsoFile), $html);
    }

    public function test_gli_errori_degli_step_portano_alla_diagnosi(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()->andReturn(['ok' => false, 'error' => 'Access denied', 'tables' => 0]);
        });

        $this->from('/install/database')->post('/install/database', [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'demo', 'username' => 'root', 'password' => 'x',
        ]);

        $this->get('/install/database')->assertOk()->assertSee(route('installer.diagnosi'), false);
    }

    public function test_pagina_requisiti_raggiungibile_quando_non_installata(): void
    {
        $this->get('/install')
            ->assertOk()
            ->assertSee('Requisiti di sistema');
    }

    public function test_installer_bloccato_quando_gia_installata(): void
    {
        file_put_contents($this->lockFile, 'test');

        $this->get('/install')->assertRedirect('/login');
        $this->get('/login')->assertOk();
    }

    public function test_installer_disabilitato_chiude_le_rotte_anche_con_lock_presente(): void
    {
        // INSTALLER_ENABLED=false deve CHIUDERE il wizard, non saltare il lock:
        // su un'app installata nessuna rotta /install* può riscrivere il .env
        config(['installer.enabled' => false]);
        file_put_contents($this->lockFile, 'test');
        $env = (string) file_get_contents((string) config('installer.env_file'));

        $this->get('/install')->assertNotFound();
        $this->get('/install/admin')->assertNotFound();
        $this->get('/install/database')->assertNotFound();
        $this->post('/install/admin', $this->datiAdmin())->assertNotFound();
        $this->post('/install/database', [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'x', 'username' => 'u',
        ])->assertNotFound();

        $this->assertSame($env, file_get_contents((string) config('installer.env_file')));
        // Il resto dell'app resta servito normalmente
        $this->get('/login')->assertOk();
    }

    public function test_installer_disabilitato_senza_lock_non_apre_il_wizard(): void
    {
        config(['installer.enabled' => false]);

        $this->get('/install')->assertNotFound();
        $this->post('/install/database', [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'x', 'username' => 'u',
        ])->assertNotFound();
    }

    public function test_step_database_mostra_il_form(): void
    {
        $this->get('/install/database')
            ->assertOk()
            ->assertSee('Configurazione database')
            ->assertSee('name="host"', false);
    }

    public function test_database_store_con_connessione_fallita_mostra_errore(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()
                ->andReturn(['ok' => false, 'error' => 'Access denied', 'tables' => 0]);
            $mock->shouldReceive('writeEnv')->never();
            $mock->shouldReceive('installaSchema')->never();
        });

        $this->from('/install/database')
            ->post('/install/database', [
                'host' => '127.0.0.1', 'port' => 3306,
                'database' => 'demo', 'username' => 'root', 'password' => 'wrong',
            ])
            ->assertRedirect('/install/database')
            ->assertSessionHasErrors('database');
    }

    public function test_database_store_valido_installa_lo_schema_e_solo_dopo_scrive_env(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()->andReturn(['ok' => true, 'error' => null, 'tables' => 0, 'tabelle' => [], 'installata' => false, 'server' => '8.0.36']);
            $mock->shouldReceive('installaSchema')->once()->ordered()->andReturn(['tabelle' => 94, 'migrazioni' => 66]);
            $mock->shouldReceive('writeEnv')->once()->ordered()->withArgs(fn (array $v) => ($v['DB_DATABASE'] ?? null) === 'demo'
                && ($v['APP_URL'] ?? null) === 'http://localhost/gestionale/public');
        });

        // App servita da una sottocartella (hosting condiviso): APP_URL la include
        $this->call('POST', 'http://localhost/gestionale/public/install/database', [
            'host' => '127.0.0.1', 'port' => 3306,
            'database' => 'demo', 'username' => 'root', 'password' => '',
        ], [], [], ['SCRIPT_NAME' => '/gestionale/public/index.php', 'SCRIPT_FILENAME' => '/var/www/gestionale/public/index.php', 'PHP_SELF' => '/gestionale/public/index.php'])
            ->assertRedirect(route('installer.admin'))->assertSessionHas('success')->assertCookie('installer_token');

        $this->assertFileExists($this->inCorsoFile, 'Dopo lo schema il wizard segna che è in corso');
    }

    public function test_sito_in_https_scrive_app_url_e_cookie_di_sessione_solo_sicuro(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()->andReturn(['ok' => true, 'error' => null, 'tables' => 0, 'tabelle' => [], 'installata' => false, 'server' => '8.0.36']);
            $mock->shouldReceive('installaSchema')->once()->andReturn(['tabelle' => 94, 'migrazioni' => 66]);
            $mock->shouldReceive('writeEnv')->once()->withArgs(fn (array $v) => ($v['APP_URL'] ?? null) === 'https://associazione.example'
                && ($v['SESSION_SECURE_COOKIE'] ?? null) === 'true');
        });

        $this->call('POST', 'https://associazione.example/install/database', [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'demo', 'username' => 'root', 'password' => '',
        ])->assertRedirect(route('installer.admin'));
    }

    public function test_sito_in_http_non_forza_il_cookie_di_sessione_sicuro(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()->andReturn(['ok' => true, 'error' => null, 'tables' => 0, 'tabelle' => [], 'installata' => false, 'server' => '8.0.36']);
            $mock->shouldReceive('installaSchema')->once()->andReturn(['tabelle' => 94, 'migrazioni' => 66]);
            $mock->shouldReceive('writeEnv')->once()->withArgs(fn (array $v) => ($v['APP_URL'] ?? null) === 'http://associazione.example'
                && ! array_key_exists('SESSION_SECURE_COOKIE', $v));
        });

        $this->call('POST', 'http://associazione.example/install/database', [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'demo', 'username' => 'root', 'password' => '',
        ])->assertRedirect(route('installer.admin'));
    }

    public function test_app_url_non_valido_non_viene_scritto_nel_env(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()->andReturn(['ok' => true, 'error' => null, 'tables' => 0, 'tabelle' => [], 'installata' => false, 'server' => '8.0.36']);
            $mock->shouldReceive('installaSchema')->once()->andReturn(['tabelle' => 94, 'migrazioni' => 66]);
            // La configurazione del database si scrive comunque, l'APP_URL no
            $mock->shouldReceive('writeEnv')->once()->withArgs(fn (array $v) => ($v['DB_DATABASE'] ?? null) === 'demo'
                && ! array_key_exists('APP_URL', $v) && ! array_key_exists('SESSION_SECURE_COOKIE', $v));
        });

        // Host oltre i 255 caratteri ammessi per APP_URL (etichette da 63)
        $host = implode('.', array_fill(0, 5, str_repeat('a', 63))).'.example';
        $this->call('POST', 'http://'.$host.'/install/database', [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'demo', 'username' => 'root', 'password' => '',
        ])->assertRedirect(route('installer.admin'));
    }

    public function test_valori_con_a_capo_o_host_non_valido_vengono_rifiutati_dalla_validazione(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->never();
            $mock->shouldReceive('writeEnv')->never();
        });
        $base = ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'demo', 'username' => 'root', 'password' => 'ok'];

        // Una riga iniettata nel .env diventerebbe un'altra variabile
        $this->from('/install/database')->post('/install/database', ['password' => "segreta\nAPP_DEBUG=true"] + $base)
            ->assertRedirect('/install/database')->assertSessionHasErrors('password');
        $this->from('/install/database')->post('/install/database', ['username' => "root\r\nX=1"] + $base)
            ->assertSessionHasErrors('username');
        // (le risposte JSON di errore sono riservate ad api/*: qui la
        // validazione fallita redirige con gli errori in sessione)
        $this->from('/install/database')->post('/install/database/test', ['host' => "db\nX=1"] + $base)
            ->assertRedirect('/install/database')->assertSessionHasErrors('host');

        // Host: solo nome host o IP (localhost e rete privata restano ammessi)
        $this->from('/install/database')->post('/install/database/test', ['host' => 'db host; drop'] + $base)
            ->assertSessionHasErrors('host');
        $this->from('/install/database')->post('/install/database/test', ['host' => 'mysql://evil'] + $base)
            ->assertSessionHasErrors('host');
    }

    public function test_host_locali_e_di_rete_privata_passano_la_validazione(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->times(4)->andReturn(['ok' => true, 'error' => null, 'tables' => 0, 'installata' => false]);
        });

        foreach (['localhost', '10.0.0.5', '::1', 'db_1.internal'] as $host) {
            $this->postJson('/install/database/test', ['host' => $host, 'port' => 3306, 'database' => 'demo', 'username' => 'root'])
                ->assertOk()->assertJson(['ok' => true]);
        }
    }

    public function test_con_il_super_admin_creato_il_wizard_e_chiuso_anche_per_il_browser_che_installava(): void
    {
        $this->seed(RolesSeeder::class);
        Utente::factory()->superAdmin()->create();
        $token = app(InstallerService::class)->segnaWizardInCorso();

        // Prima il browser con il cookie restava sul wizard (email, fine) per
        // due ore: ora ogni rotta /install* chiude e scrive il lock
        foreach (['/install', '/install/database', '/install/admin'] as $url) {
            $this->withUnencryptedCookie('installer_token', $token)->get($url)->assertRedirect('/login');
            $this->assertFileExists($this->lockFile, $url);
            $this->assertFileDoesNotExist($this->inCorsoFile, $url);
            File::delete($this->lockFile);
            $token = app(InstallerService::class)->segnaWizardInCorso();
        }

        $this->withUnencryptedCookie('installer_token', $token)->post('/install/database', [
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'demo', 'username' => 'root',
        ])->assertRedirect('/login');
        $this->assertFileExists($this->lockFile);
    }

    public function test_import_schema_fallito_mostra_l_errore_e_non_tocca_env(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()->andReturn(['ok' => true, 'error' => null, 'tables' => 0, 'tabelle' => [], 'installata' => false, 'server' => '8.0.36']);
            $mock->shouldReceive('installaSchema')->once()->andThrow(new \RuntimeException('Errore nell\'istruzione 12 di 200 dello schema (CREATE TABLE `x`): Access denied'));
            $mock->shouldReceive('writeEnv')->never();
        });

        $this->from('/install/database')
            ->post('/install/database', [
                'host' => '127.0.0.1', 'port' => 3306,
                'database' => 'demo', 'username' => 'root', 'password' => '',
            ])
            ->assertRedirect('/install/database')
            ->assertSessionHasErrors('database');

        $this->assertStringContainsString('istruzione 12 di 200', session('errors')->first('database'));
        $this->assertFileDoesNotExist($this->inCorsoFile);
    }

    public function test_database_non_vuoto_elenca_le_tabelle_dell_app_che_verrebbero_cancellate(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()
                ->andReturn(['ok' => true, 'error' => null, 'tables' => 3, 'tabelle' => ['utenti', 'wp_posts', 'soci'], 'installata' => false, 'server' => '8.0.36']);
            $mock->shouldReceive('installaSchema')->never();
        });

        $this->from('/install/database')
            ->post('/install/database', [
                'host' => '127.0.0.1', 'port' => 3306,
                'database' => 'demo', 'username' => 'root', 'password' => '',
            ])
            ->assertRedirect('/install/database')
            ->assertInvalid(['database' => 'soci, utenti']);

        $this->assertStringNotContainsString('wp_posts', json_encode(session('errors')));
    }

    public function test_step_admin_crea_super_admin_e_associazione(): void
    {
        $this->seed(RolesSeeder::class);

        $this->post('/install/admin', $this->datiAdmin())->assertRedirect(route('benvenuto'));

        $admin = Utente::query()->where('email', 'mario@apsdemo.it')->firstOrFail();
        $this->assertSame('super_admin', $admin->ruolo);
        $this->assertTrue($admin->hasRole('super_admin'));
        $this->assertDatabaseHas('associazioni', ['nome' => 'APS Demo', 'email' => 'info@apsdemo.it']);
    }

    public function test_step_admin_chiude_l_installazione_nella_stessa_richiesta(): void
    {
        $this->seed(RolesSeeder::class);
        $token = app(InstallerService::class)->segnaWizardInCorso();
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('collegaStorage')->once()->andReturnTrue();
        });

        $risposta = $this->withUnencryptedCookie('installer_token', $token)
            ->post('/install/admin', $this->datiAdmin());

        $risposta->assertRedirect(route('benvenuto'));
        // Lock scritto, marcatore eliminato, cookie del wizard dimenticato
        $this->assertFileExists($this->lockFile);
        $this->assertFileDoesNotExist($this->inCorsoFile);
        $cookie = $risposta->getCookie('installer_token', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isCleared(), 'Il cookie installer_token va scaduto');
        // Amministratore già autenticato
        $this->assertAuthenticatedAs(Utente::query()->where('email', 'mario@apsdemo.it')->firstOrFail());

        // Ogni rotta del wizard, anche con il cookie vecchio, porta al login
        foreach (['/install', '/install/database', '/install/admin'] as $url) {
            $this->withUnencryptedCookie('installer_token', $token)->get($url)->assertRedirect('/login');
        }
        $this->withUnencryptedCookie('installer_token', $token)
            ->post('/install/admin', $this->datiAdmin(['email' => 'altro@apsdemo.it']))
            ->assertRedirect('/login');
        $this->assertSame(1, Utente::query()->where('ruolo', 'super_admin')->count());
    }

    public function test_le_rotte_email_e_done_del_vecchio_wizard_non_esistono_piu(): void
    {
        $this->assertFalse(Route::has('installer.email'));
        $this->assertFalse(Route::has('installer.email.store'));
        $this->assertFalse(Route::has('installer.done'));

        // Non installata: la rotta non c'è (il middleware lascia passare /install*)
        $this->get('/install/email')->assertNotFound();
        $this->get('/install/done')->assertNotFound();
    }

    public function test_pagina_di_benvenuto_mostra_storage_cron_e_avviso_email(): void
    {
        $this->seed(RolesSeeder::class);
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('collegaStorage')->once()->andReturnFalse();
        });
        config(['mail.default' => 'log']);

        $this->post('/install/admin', $this->datiAdmin())->assertRedirect(route('benvenuto'));

        $this->get(route('benvenuto'))
            ->assertOk()
            ->assertSee('Installazione completata')
            ->assertSee('Cron Jobs')
            ->assertSee('storage:link')
            // Comando cron con il percorso reale, lo stesso dell'avviso in dashboard (#69)
            ->assertSee(app(StatoCron::class)->comando())
            ->assertSee('avviso-email', false)
            ->assertSee(route('impostazioni-sistema.index', ['sezione' => 'email']), false);
    }

    public function test_pagina_di_benvenuto_raggiungibile_anche_con_2fa_obbligatoria(): void
    {
        config(['sicurezza.super_admin_2fa_obbligatoria' => true]);
        $this->seed(RolesSeeder::class);

        $this->post('/install/admin', $this->datiAdmin())->assertRedirect(route('benvenuto'));
        $this->get(route('benvenuto'))->assertOk()->assertSee('Installazione completata');
        // Il resto porta al profilo per attivarla
        $this->get('/dashboard')->assertRedirect(route('profile.show'));
    }

    public function test_pagina_di_benvenuto_solo_per_il_super_admin(): void
    {
        file_put_contents($this->lockFile, 'test');
        $this->seed(RolesSeeder::class);

        $this->get('/benvenuto')->assertRedirect('/login');
        $this->actingAs(Utente::factory()->create())->get('/benvenuto')->assertForbidden();
    }

    public function test_dashboard_avvisa_il_super_admin_se_le_email_non_partono(): void
    {
        file_put_contents($this->lockFile, 'test');
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->superAdmin()->create();

        foreach (['log', 'array'] as $mailer) {
            config(['mail.default' => $mailer]);
            $this->actingAs($admin)->get('/dashboard')->assertOk()
                ->assertSee('avviso-smtp', false)
                ->assertSee(route('impostazioni-sistema.index', ['sezione' => 'email']), false);
        }

        config(['mail.default' => 'smtp']);
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertDontSee('avviso-smtp', false);
    }

    public function test_installazione_manuale_da_cli_viene_riconosciuta_e_crea_il_lock(): void
    {
        $this->seed(RolesSeeder::class);
        Utente::factory()->superAdmin()->create();

        // Nessun lock, ma il super admin esiste: il middleware riconosce
        // l'installazione manuale e scrive il lock senza passare dal wizard
        $this->get('/login')->assertOk();
        $this->assertFileExists($this->lockFile);
    }

    public function test_password_debole_viene_rifiutata(): void
    {
        $this->post('/install/admin', [
            'associazione_nome' => 'APS Demo',
            'associazione_email' => 'info@apsdemo.it',
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario@apsdemo.it',
            'password' => 'corta1',
            'password_confirmation' => 'corta1',
        ])->assertSessionHasErrors('password');
    }

    public function test_database_non_vuoto_richiede_conferma_esplicita(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->twice()
                ->andReturn(['ok' => true, 'error' => null, 'tables' => 12, 'tabelle' => ['wp_posts', 'wp_users'], 'installata' => false, 'server' => '8.0.36']);
            $mock->shouldReceive('writeEnv')->once();
            $mock->shouldReceive('installaSchema')->once()->andReturn(['tabelle' => 94, 'migrazioni' => 66]);
        });

        $payload = [
            'host' => '127.0.0.1', 'port' => 3306,
            'database' => 'demo', 'username' => 'root', 'password' => '',
        ];

        // Senza conferma: errore
        $this->from('/install/database')
            ->post('/install/database', $payload)
            ->assertRedirect('/install/database')
            ->assertSessionHasErrors('database');

        // Con conferma esplicita: procede
        $this->post('/install/database', $payload + ['consenti_non_vuoto' => 1])
            ->assertRedirect(route('installer.admin'));
    }

    public function test_database_gia_installato_non_viene_mai_sovrascritto_dal_wizard(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()
                ->andReturn(['ok' => true, 'error' => null, 'tables' => 94, 'installata' => true]);
            $mock->shouldReceive('writeEnv')->never();
            $mock->shouldReceive('installaSchema')->never();
        });

        // Nemmeno con la conferma di sovrascrittura
        $this->from('/install/database')
            ->post('/install/database', [
                'host' => '127.0.0.1', 'port' => 3306,
                'database' => 'demo', 'username' => 'root', 'password' => '',
                'consenti_non_vuoto' => 1,
            ])
            ->assertRedirect('/install/database')
            ->assertSessionHasErrors('database');

        $this->assertStringContainsString('app:disinstalla', session('errors')->first('database'));
    }

    public function test_lock_assente_ma_app_installata_chiude_il_wizard(): void
    {
        $this->seed(RolesSeeder::class);
        Utente::factory()->superAdmin()->create();

        $this->get('/install')->assertRedirect('/login');
        $this->assertFileExists($this->lockFile);

        $this->post('/install/database', [
            'host' => '127.0.0.1', 'port' => 3306,
            'database' => 'demo', 'username' => 'root', 'password' => '',
        ])->assertRedirect('/login');
    }

    public function test_endpoint_ajax_test_connessione(): void
    {
        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('testDatabase')->once()
                ->andReturn(['ok' => true, 'error' => null, 'tables' => 3, 'installata' => false]);
        });

        $this->postJson('/install/database/test', [
            'host' => '127.0.0.1', 'port' => 3306,
            'database' => 'demo', 'username' => 'root', 'password' => '',
        ])->assertOk()->assertJson(['ok' => true, 'tables' => 3, 'installata' => false]);
    }

    public function test_dati_demo_opzionali_creano_i_contenuti(): void
    {
        $this->seed(RolesSeeder::class);

        $this->post('/install/admin', [
            'associazione_nome' => 'APS Reale',
            'associazione_email' => 'info@apsreale.it',
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario@apsreale.it',
            'password' => 'SuperSegreta123',
            'password_confirmation' => 'SuperSegreta123',
            'dati_demo' => 1,
        ])->assertRedirect(route('benvenuto'));

        $this->assertDatabaseHas('associazioni', ['nome' => 'Associazione Demo']);
        $this->assertDatabaseHas('soci', ['cognome' => 'Verdi', 'email' => 'anna.verdi@demo.test']);
        $this->assertDatabaseHas('eventi', ['titolo' => 'Assemblea annuale']);
        // Nessun account utente demo
        $this->assertSame(1, Utente::query()->count());
    }

    /** .env di prova isolato con BACKUP_ARCHIVE_PASSWORD vuota (come .env.example) */
    private function envConPasswordBackupVuota(): string
    {
        $env = sys_get_temp_dir().'/installer_test_'.uniqid().'.env';
        file_put_contents($env, "APP_NAME=Demo\nBACKUP_ARCHIVE_PASSWORD=\n");
        config(['installer.env_file' => $env]);
        $this->beforeApplicationDestroyed(fn () => File::delete($env));

        return $env;
    }

    public function test_il_wizard_genera_la_password_dei_backup_e_la_mostra_una_volta(): void
    {
        $env = $this->envConPasswordBackupVuota();
        $this->seed(RolesSeeder::class);

        $this->partialMock(InstallerService::class, function ($mock) {
            $mock->shouldReceive('collegaStorage')->andReturnTrue();
        });

        $this->post('/install/admin', $this->datiAdmin())->assertRedirect(route('benvenuto'));

        $password = (string) (Dotenv::parse((string) file_get_contents($env))['BACKUP_ARCHIVE_PASSWORD'] ?? '');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $password);
        // Il segnale sopravvive alla rigenerazione della sessione del login
        $this->assertTrue(session(InstallerService::SESSIONE_PASSWORD_BACKUP));

        $this->get('/benvenuto')->assertOk()->assertSee($password)->assertSee('BACKUP_ARCHIVE_PASSWORD');
        // Mostrata una sola volta: il segnale in sessione è consumato
        $this->assertNull(session(InstallerService::SESSIONE_PASSWORD_BACKUP));
        $this->get('/benvenuto')->assertOk()->assertDontSee($password);
    }

    public function test_installazione_esistente_senza_password_backup_non_la_riceve_in_automatico(): void
    {
        // Compatibilità: il lock perso o l'installazione da CLI passano da
        // markInstalled, non dal wizard: niente password generata di nascosto
        $env = $this->envConPasswordBackupVuota();
        $this->seed(RolesSeeder::class);
        Utente::factory()->superAdmin()->create();

        $this->get('/login')->assertOk();

        $this->assertFileExists($this->lockFile);
        $this->assertSame('', Dotenv::parse((string) file_get_contents($env))['BACKUP_ARCHIVE_PASSWORD'] ?? '');
    }
}
