<?php

namespace Tests\Feature\Installer;

use App\Services\Installer\AllineamentoSchemaService;
use App\Services\Installer\InstallerService;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;
use Tests\TestCase;

/**
 * Allineamento REALE dello schema su MySQL/MariaDB: tabelle e colonne
 * cancellate a mano vengono ricreate dalle definizioni di schema.sql, i dati
 * restano, il secondo giro non fa nulla, con il lock occupato non cambia
 * niente e il middleware ripara al primo caricamento dopo un cambio di
 * versione. Si attiva con INSTALLER_TEST_MYSQL_DSN (vedi
 * InstallaSchemaMysqlTest); usa un database dedicato con suffisso _allinea.
 */
class AllineamentoSchemaMysqlTest extends TestCase
{
    /** @var array{host: string, port: int, database: string, username: string, password: string} */
    private array $cfg;

    private PDO $server;

    private ?string $marcatoreOriginale = null;

    private string $lockFile;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = (string) env('INSTALLER_TEST_MYSQL_DSN', '');
        if ($dsn === '') {
            $this->markTestSkipped('Imposta INSTALLER_TEST_MYSQL_DSN per provare l\'allineamento dello schema su MySQL.');
        }

        $parti = parse_url($dsn);
        if ($parti === false || ($parti['scheme'] ?? '') !== 'mysql' || blank($parti['path'] ?? '')) {
            $this->fail('INSTALLER_TEST_MYSQL_DSN non valido: atteso mysql://utente:password@host:porta/database');
        }

        $database = ltrim($parti['path'], '/').'_allinea';
        if (! str_contains($database, 'test')) {
            $this->fail('Per sicurezza il database di prova deve contenere "test" nel nome: '.$database);
        }

        $this->cfg = [
            'host' => $parti['host'] ?? '127.0.0.1',
            'port' => (int) ($parti['port'] ?? 3306),
            'database' => $database,
            'username' => urldecode($parti['user'] ?? 'root'),
            'password' => urldecode($parti['pass'] ?? ''),
        ];

        $this->server = $this->pdo();
        $this->server->exec("DROP DATABASE IF EXISTS `{$database}`");
        $this->server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        config(['cache.default' => 'array']);
        app(InstallerService::class)->installaSchema($this->cfg);

        // Il marcatore vive in storage/app: quello della copia di lavoro si
        // rimette com'era
        $file = AllineamentoSchemaService::fileMarcatore();
        $this->marcatoreOriginale = is_file($file) ? (string) file_get_contents($file) : null;
        File::delete($file);

        $this->lockFile = sys_get_temp_dir().'/allinea_test_'.uniqid().'.lock';
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            DB::purge('mysql');
            $this->server->exec("DROP DATABASE IF EXISTS `{$this->cfg['database']}`");

            $file = AllineamentoSchemaService::fileMarcatore();
            $this->marcatoreOriginale === null ? File::delete($file) : File::put($file, $this->marcatoreOriginale);
            File::delete($this->lockFile);
        }

        parent::tearDown();
    }

    private function pdo(): PDO
    {
        return new PDO(
            sprintf('mysql:host=%s;port=%d', $this->cfg['host'], $this->cfg['port']),
            $this->cfg['username'],
            $this->cfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    private function showCreate(string $tabella): string
    {
        return (string) (array_values((array) DB::connection('mysql')->selectOne("SHOW CREATE TABLE `{$tabella}`"))[1] ?? '');
    }

    /** Toglie a mano una colonna e una tabella, come un aggiornamento finito a metà */
    private function rovinaLoSchema(): void
    {
        $db = DB::connection('mysql');
        $db->table('accessi')->insert([
            'id' => (string) Str::uuid(), 'guard' => 'web', 'email_tentata' => 'mario@prova.test',
            'ip' => '10.0.0.1', 'user_agent' => 'da perdere', 'esito' => 'ok', 'created_at' => now(),
        ]);
        $db->statement('ALTER TABLE `accessi` DROP COLUMN `user_agent`');
        $db->statement('SET FOREIGN_KEY_CHECKS = 0');
        $db->statement('DROP TABLE `cache`');
        $db->statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function test_colonna_e_tabella_cancellate_vengono_ricreate_i_dati_restano_e_il_secondo_giro_non_fa_nulla(): void
    {
        $accessiOriginale = $this->showCreate('accessi');
        $cacheOriginale = $this->showCreate('cache');
        $this->rovinaLoSchema();

        $this->assertSame(0, Artisan::call('app:allinea-schema'));

        $this->assertSame($accessiOriginale, $this->showCreate('accessi'), 'Stessa definizione e stessa posizione della colonna');
        $this->assertSame($cacheOriginale, $this->showCreate('cache'));
        $riga = DB::connection('mysql')->table('accessi')->where('email_tentata', 'mario@prova.test')->first();
        $this->assertNotNull($riga, 'I dati restano');
        $this->assertSame('10.0.0.1', $riga->ip);
        $this->assertNull($riga->user_agent);

        $marcatore = app(AllineamentoSchemaService::class)->marcatore();
        $this->assertSame(AllineamentoSchemaService::versioneApp(), $marcatore['versione']);
        $this->assertSame(['cache'], $marcatore['esito']['tabelle_aggiunte']);
        $this->assertSame(['accessi.user_agent'], $marcatore['esito']['colonne_aggiunte']);
        $this->assertSame([], $marcatore['esito']['errori']);

        // Idempotente
        $esito = app(AllineamentoSchemaService::class)->allinea();
        $this->assertTrue($esito['eseguito']);
        $this->assertSame([], $esito['tabelle_aggiunte']);
        $this->assertSame([], $esito['colonne_aggiunte']);
        $this->assertSame([], $esito['errori']);
        $this->assertSame([], $marcatore['esito']['indici_non_applicati']);

        // Colonna con un indice: torna la colonna, l'indice viene segnalato
        DB::connection('mysql')->statement('ALTER TABLE `accessi` DROP COLUMN `email_tentata`');
        $esito = app(AllineamentoSchemaService::class)->allinea();
        $this->assertSame(['accessi.email_tentata'], $esito['colonne_aggiunte']);
        $this->assertSame(['accessi: KEY `idx_accessi_email_data` (`email_tentata`,`created_at`)'], $esito['indici_non_applicati']);
    }

    public function test_con_il_lock_occupato_non_cambia_nulla(): void
    {
        $this->rovinaLoSchema();
        $altro = $this->pdo();
        $nome = AllineamentoSchemaService::nomeLock(DB::connection('mysql'));
        $this->assertSame(1, (int) $altro->query('SELECT GET_LOCK('.$altro->quote($nome).', 0)')->fetchColumn());

        try {
            $esito = app(AllineamentoSchemaService::class)->allinea();

            $this->assertFalse($esito['eseguito']);
            $this->assertTrue($esito['lock_occupato']);
            $this->assertFalse(DB::connection('mysql')->getSchemaBuilder()->hasColumn('accessi', 'user_agent'));
            $this->assertFalse(DB::connection('mysql')->getSchemaBuilder()->hasTable('cache'));

            // Il comando non scrive il marcatore: lo farà chi ha il lock
            $this->assertSame(0, Artisan::call('app:allinea-schema'));
            $this->assertNull(app(AllineamentoSchemaService::class)->marcatore());
        } finally {
            $altro->query('SELECT RELEASE_LOCK('.$altro->quote($nome).')');
        }
    }

    public function test_il_middleware_ripara_quando_il_marcatore_e_di_un_altra_versione(): void
    {
        config([
            'installer.enforce_in_tests' => true,
            'installer.lock_file' => $this->lockFile,
            'session.driver' => 'array',
        ]);
        File::put($this->lockFile, 'test');
        // Super admin presente, altrimenti EnsureInstalled non conta il lock
        app(InstallerService::class)->createAdmin([
            'associazione_nome' => 'APS', 'associazione_email' => 'info@aps.test',
            'nome' => 'Mario', 'cognome' => 'Rossi', 'email' => 'mario@aps.test', 'password' => 'SuperSegreta123',
        ]);
        $servizio = app(AllineamentoSchemaService::class);
        File::put(AllineamentoSchemaService::fileMarcatore(), (string) json_encode([
            'versione' => '0.0.0-vecchia', 'data' => now()->toIso8601String(),
            'esito' => ['eseguito' => true, 'lock_occupato' => false, 'motivo' => null, 'tabelle_aggiunte' => [], 'colonne_aggiunte' => [], 'errori' => []],
        ]));
        $this->rovinaLoSchema();

        $this->get('/login')->assertOk();

        $this->assertTrue(DB::connection('mysql')->getSchemaBuilder()->hasColumn('accessi', 'user_agent'));
        $this->assertTrue(DB::connection('mysql')->getSchemaBuilder()->hasTable('cache'));
        $marcatore = $servizio->marcatore();
        $this->assertSame(AllineamentoSchemaService::versioneApp(), $marcatore['versione']);
        $this->assertSame(['accessi.user_agent'], $marcatore['esito']['colonne_aggiunte']);

        // Marcatore aggiornato: la richiesta dopo non rifà nulla
        DB::connection('mysql')->statement('ALTER TABLE `accessi` DROP COLUMN `user_agent`');
        $this->get('/login')->assertOk();
        $this->assertFalse(DB::connection('mysql')->getSchemaBuilder()->hasColumn('accessi', 'user_agent'));
    }

    public function test_con_migration_in_sospeso_il_middleware_e_il_comando_non_toccano_lo_schema(): void
    {
        config([
            'installer.enforce_in_tests' => true,
            'installer.lock_file' => $this->lockFile,
            'session.driver' => 'array',
        ]);
        File::put($this->lockFile, 'test');
        app(InstallerService::class)->createAdmin([
            'associazione_nome' => 'APS', 'associazione_email' => 'info@aps.test',
            'nome' => 'Mario', 'cognome' => 'Rossi', 'email' => 'mario@aps.test', 'password' => 'SuperSegreta123',
        ]);
        $servizio = app(AllineamentoSchemaService::class);
        File::put(AllineamentoSchemaService::fileMarcatore(), (string) json_encode([
            'versione' => '0.0.0-vecchia', 'data' => now()->toIso8601String(),
            'esito' => ['eseguito' => true, 'lock_occupato' => false, 'motivo' => null, 'tabelle_aggiunte' => [], 'colonne_aggiunte' => [], 'errori' => []],
        ]));
        $this->rovinaLoSchema();

        // Pacchetto nuovo caricato via FTP senza migrate: la migration che
        // crea `cache` risulta non eseguita
        $db = DB::connection('mysql');
        $migration = (string) $db->table('migrations')->where('migration', 'like', '%create_cache_table')->value('migration');
        $this->assertNotSame('', $migration);
        $riga = (array) $db->table('migrations')->where('migration', $migration)->first();
        $db->table('migrations')->where('migration', $migration)->delete();

        $this->get('/login')->assertOk();
        $this->assertFalse($db->getSchemaBuilder()->hasTable('cache'), 'Lo schema resta alle migration');
        $this->assertFalse($db->getSchemaBuilder()->hasColumn('accessi', 'user_agent'));
        $this->assertSame('0.0.0-vecchia', data_get($servizio->marcatore(), 'versione'), 'Marcatore non aggiornato: si riprova');

        $this->assertSame(1, Artisan::call('app:allinea-schema'));
        $this->assertSame('0.0.0-vecchia', data_get($servizio->marcatore(), 'versione'));

        // L'esito "in sospeso" resta in cache per un minuto: la richiesta dopo
        // non rilegge i file delle migration
        $this->assertTrue(Cache::get(AllineamentoSchemaService::chiaveCacheMigrationInSospeso()));

        // Dopo il migrate (qui: registro ripristinato, e la cache che il
        // migrate dimentica) il caricamento allinea
        $db->table('migrations')->insert($riga);
        event(new MigrationsEnded('up'));
        $this->assertNull(Cache::get(AllineamentoSchemaService::chiaveCacheMigrationInSospeso()));
        $this->get('/login')->assertOk();
        $this->assertTrue($db->getSchemaBuilder()->hasTable('cache'));
        $this->assertTrue($db->getSchemaBuilder()->hasColumn('accessi', 'user_agent'));
        $this->assertSame(AllineamentoSchemaService::versioneApp(), data_get($servizio->marcatore(), 'versione'));
    }
}
