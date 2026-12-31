<?php

namespace Tests\Feature\Installer;

use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Installer\InstallerService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * php artisan app:installa (#472). La creazione delle tabelle su un database
 * vuoto si prova su MySQL e MariaDB veri: InstallaSchemaMysqlTest e
 * .github/prova-docker.sh.
 */
class AppInstallaTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Lanterna-Velluto-Fiume-42';

    private const OPZIONI = [
        '--associazione' => 'Circolo Aurora', '--email-associazione' => 'info@circolo.example',
        '--nome' => 'Ada', '--cognome' => 'Prova', '--email' => 'Admin@Circolo.example',
    ];

    private string $cartella;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->cartella = sys_get_temp_dir().'/app_installa_'.uniqid();
        // public/storage c'è già: il comando non deve toccare quello vero
        mkdir($this->cartella.'/storage', recursive: true);
        $this->app->usePublicPath($this->cartella);
        config([
            'installer.env_file' => $this->cartella.'/.env',
            'installer.lock_file' => $this->cartella.'/installed.lock',
            'installer.in_progress_file' => $this->cartella.'/in-corso',
            'backup.backup.password' => null,
        ]);
        putenv('INSTALLA_PASSWORD');
    }

    protected function tearDown(): void
    {
        putenv('INSTALLA_PASSWORD');
        File::deleteDirectory($this->cartella);
        parent::tearDown();
    }

    public function test_crea_associazione_e_super_admin_senza_scrivere_il_env(): void
    {
        putenv('INSTALLA_PASSWORD='.self::PASSWORD);

        $this->artisan('app:installa', self::OPZIONI)
            ->expectsOutputToContain('/login con admin@circolo.example')
            ->expectsOutputToContain('BACKUP_ARCHIVE_PASSWORD')
            ->assertSuccessful();

        $admin = Utente::query()->sole();
        $this->assertSame(['admin@circolo.example', 'Ada', 'Prova', 'super_admin'], [$admin->email, $admin->nome, $admin->cognome, $admin->ruolo]);
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password_hash));
        $this->assertTrue($admin->hasRole('super_admin'));
        $this->assertSame('Circolo Aurora', Associazione::query()->findOrFail($admin->associazione_id)->nome);
        $this->assertFileExists($this->cartella.'/installed.lock');
        $this->assertFileDoesNotExist($this->cartella.'/in-corso');
        $this->assertFileDoesNotExist($this->cartella.'/.env', 'Il modello di sviluppo accenderebbe APP_DEBUG');
    }

    public function test_senza_opzioni_chiede_tutto_e_la_password_due_volte(): void
    {
        $this->artisan('app:installa')
            ->expectsQuestion('Email con cui accedi', 'ada@circolo.example')
            ->expectsQuestion('Nome dell\'associazione', 'Circolo Aurora')
            ->expectsQuestion('Email dell\'associazione', 'info@circolo.example')
            ->expectsQuestion('Il tuo nome', 'Ada')
            ->expectsQuestion('Il tuo cognome', 'Prova')
            ->expectsQuestion('Password', self::PASSWORD)
            ->expectsQuestion('Ripeti la password', self::PASSWORD)
            ->assertSuccessful();
        $this->assertSame('ada@circolo.example', Utente::query()->sole()->email);
    }

    public function test_dati_sbagliati_non_lasciano_niente(): void
    {
        // Password debole
        putenv('INSTALLA_PASSWORD=password');
        $this->artisan('app:installa', self::OPZIONI)->assertFailed();
        // Email non valida
        putenv('INSTALLA_PASSWORD='.self::PASSWORD);
        $this->artisan('app:installa', ['--email' => 'non-una-email'] + self::OPZIONI)->assertFailed();
        // Le due password non coincidono
        putenv('INSTALLA_PASSWORD');
        $this->artisan('app:installa', self::OPZIONI)
            ->expectsQuestion('Password', self::PASSWORD)->expectsQuestion('Ripeti la password', 'Altra-Password-Lunga-7')
            ->expectsOutputToContain('non coincidono')->assertFailed();

        $this->assertSame([0, 0], [Utente::query()->count(), Associazione::query()->count()]);
        $this->assertFileDoesNotExist($this->cartella.'/installed.lock');
    }

    public function test_se_c_e_gia_un_super_admin_non_cambia_nulla(): void
    {
        Utente::factory()->superAdmin()->create(['email' => 'prima@circolo.example']);

        $this->artisan('app:installa', self::OPZIONI)->expectsOutputToContain('già installata')->assertSuccessful();
        $this->assertSame('prima@circolo.example', Utente::query()->sole()->email);
        $this->assertFileExists($this->cartella.'/installed.lock');
    }

    public function test_senza_app_key_si_ferma(): void
    {
        config(['app.key' => '']);
        $this->artisan('app:installa', self::OPZIONI)->expectsOutputToContain('Manca APP_KEY')->assertFailed();
    }

    public function test_un_database_con_tabelle_a_meta_non_si_sovrascrive(): void
    {
        putenv('INSTALLA_PASSWORD='.self::PASSWORD);
        // L'elenco delle migration è l'ultima cosa che scrive un'installazione
        DB::table('migrations')->delete();

        $this->artisan('app:installa', self::OPZIONI)->expectsOutputToContain('serve un database vuoto')->assertFailed();
        $this->assertSame(0, Utente::query()->count());
        // Chi passa da /install non può completare al posto nostro
        $this->assertFileExists($this->cartella.'/in-corso');
    }

    public function test_un_amministratore_creato_nel_frattempo_non_viene_affiancato(): void
    {
        putenv('INSTALLA_PASSWORD='.self::PASSWORD);
        $this->partialMock(InstallerService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('adminExists')->twice()->andReturn(false, true);
            $mock->shouldNotReceive('createAdmin');
        });

        $this->artisan('app:installa', self::OPZIONI)->expectsOutputToContain('Nel frattempo')->assertFailed();
    }

    public function test_con_un_env_scrivibile_i_backup_nascono_cifrati(): void
    {
        file_put_contents($this->cartella.'/.env', "APP_NAME=Demo\nBACKUP_ARCHIVE_PASSWORD=\n");
        putenv('INSTALLA_PASSWORD='.self::PASSWORD);

        $this->artisan('app:installa', self::OPZIONI)->expectsOutputToContain('Conserva fuori dal server')->assertSuccessful();
        $this->assertMatchesRegularExpression('/^BACKUP_ARCHIVE_PASSWORD=[A-Za-z0-9]{32}$/m', (string) file_get_contents($this->cartella.'/.env'));
    }
}
