<?php

namespace Tests\Feature\Admin;

use App\Services\Installer\InstallerService;
use App\Services\Installer\SchemaSql;
use App\Services\Update\DumpDatabasePhp;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use PDOStatement;
use RuntimeException;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Spatie\DbDumper\Compressors\GzipCompressor;
use Tests\TestCase;

/**
 * Dump in PHP puro del database (fallback dell'updater quando mysqldump non
 * c'è): si attiva con INSTALLER_TEST_MYSQL_DSN come il test dell'installer.
 */
class DumpDatabasePhpMysqlTest extends TestCase
{
    /** @var array{host: string, port: int, database: string, username: string, password: string} */
    private array $cfg;

    private PDO $server;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = (string) env('INSTALLER_TEST_MYSQL_DSN', '');
        if ($dsn === '') {
            $this->markTestSkipped('Imposta INSTALLER_TEST_MYSQL_DSN per provare il dump PHP su MySQL.');
        }
        $p = parse_url($dsn) ?: [];
        $database = ltrim((string) ($p['path'] ?? ''), '/');
        if (! str_contains($database, 'test')) {
            $this->fail('Il database di prova deve contenere "test" nel nome.');
        }
        $this->cfg = [
            'host' => $p['host'] ?? '127.0.0.1', 'port' => (int) ($p['port'] ?? 3306), 'database' => $database,
            'username' => urldecode($p['user'] ?? 'root'), 'password' => urldecode($p['pass'] ?? ''),
        ];
        $this->server = new PDO(sprintf('mysql:host=%s;port=%d', $this->cfg['host'], $this->cfg['port']), $this->cfg['username'], $this->cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->server->exec("DROP DATABASE IF EXISTS `{$database}`");
        $this->server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            DB::purge('mysql');
            $this->server->exec("DROP DATABASE IF EXISTS `{$this->cfg['database']}`");
        }
        parent::tearDown();
    }

    public function test_il_dump_contiene_struttura_e_dati_ed_e_reimportabile(): void
    {
        $installer = app(InstallerService::class);
        $installer->installaSchema($this->cfg);
        $installer->createAdmin([
            'associazione_nome' => 'APS Dump', 'associazione_email' => 'dump@prova.test',
            'nome' => 'Mario', 'cognome' => 'Rossi', 'email' => 'mario@dump.test', 'password' => 'SuperSegreta123',
        ]);

        $file = sys_get_temp_dir().'/dump_'.uniqid().'.sql.gz';
        try {
            $this->assertSame($file, (new DumpDatabasePhp)->dump($file));
            $sql = (string) gzdecode((string) file_get_contents($file));

            $this->assertStringContainsString('CREATE TABLE `utenti`', $sql);
            $this->assertStringContainsString('INSERT INTO `utenti`', $sql);
            $this->assertStringContainsString('mario@dump.test', $sql);
            $this->assertStringContainsString('INSERT INTO `roles`', $sql);
            $this->assertStringContainsString('SET FOREIGN_KEY_CHECKS = 0;', $sql);

            // Reimportato in un database vuoto ricrea tabelle e righe
            $db2 = $this->cfg['database'].'_dump';
            $this->server->exec("DROP DATABASE IF EXISTS `{$db2}`");
            $this->server->exec("CREATE DATABASE `{$db2}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            try {
                $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s', $this->cfg['host'], $this->cfg['port'], $db2), $this->cfg['username'], $this->cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                foreach (SchemaSql::istruzioni($sql) as $istruzione) {
                    $pdo->exec($istruzione);
                }
                $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM utenti')->fetchColumn());
                $this->assertGreaterThan(0, (int) $pdo->query('SELECT COUNT(*) FROM permissions')->fetchColumn());
            } finally {
                $this->server->exec("DROP DATABASE IF EXISTS `{$db2}`");
            }
        } finally {
            File::delete($file);
        }
    }

    public function test_il_dump_fotografa_tutte_le_tabelle_nello_stesso_istante(): void
    {
        config(['database.default' => 'mysql', 'database.connections.mysql' => array_merge(config('database.connections.mysql'), $this->cfg)]);
        DB::purge('mysql');
        $this->server->exec("USE `{$this->cfg['database']}`");
        foreach (['prova_a', 'prova_b'] as $tabella) {
            $this->server->exec("CREATE TABLE {$tabella} (id INT PRIMARY KEY, nome VARCHAR(20)) ENGINE=InnoDB");
            $this->server->exec("INSERT INTO {$tabella} VALUES (1, 'prima')");
        }
        $pdo = DB::connection('mysql')->getPdo();
        // Mentre si legge la prima tabella, un altro salva in tutte e due
        LetturaSpiata::$durante = function (): void {
            $this->server->exec("INSERT INTO prova_a VALUES (2, 'durante')");
            $this->server->exec("INSERT INTO prova_b VALUES (2, 'durante')");
        };
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [LetturaSpiata::class]);
        $file = sys_get_temp_dir().'/dump_'.uniqid().'.sql.gz';
        try {
            (new DumpDatabasePhp)->dump($file);
            $sql = (string) gzdecode((string) file_get_contents($file));
            $this->assertNull(LetturaSpiata::$durante, 'Le righe sono state scritte durante il dump');
            $this->assertSame(2, substr_count($sql, "'prima'"));
            $this->assertStringNotContainsString("'durante'", $sql);

            // Finito il dump la connessione torna com'era: niente transazione aperta, livello di prima
            $this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM prova_b')->fetchColumn());
            $this->server->exec("INSERT INTO prova_b VALUES (3, 'dopo')");
            $this->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM prova_b')->fetchColumn());

            // Anche se si ferma a metà lettura
            LetturaSpiata::$durante = fn () => throw new RuntimeException('Interrotto');
            try {
                (new DumpDatabasePhp)->dump($file);
                $this->fail('Doveva fermarsi');
            } catch (RuntimeException $e) {
                $this->assertSame('Interrotto', $e->getMessage());
            }
            $this->assertFileDoesNotExist($file);
            $this->server->exec("INSERT INTO prova_b VALUES (4, 'dopo')");
            $this->assertSame(4, DB::connection('mysql')->table('prova_b')->count());
        } finally {
            LetturaSpiata::$durante = null;
            File::delete($file);
        }
    }

    public function test_il_backup_senza_mysqldump_usa_il_dump_in_php(): void
    {
        app(InstallerService::class)->installaSchema($this->cfg);
        $file = sys_get_temp_dir().'/dump_'.uniqid().'.sql.gz';
        try {
            DbDumperFactory::createFromConnection('mysql')
                ->setDumpBinaryPath('/cartella-che-non-esiste')
                ->useCompressor(new GzipCompressor)
                ->dumpToFile($file);

            $this->assertStringContainsString('CREATE TABLE `utenti`', (string) gzdecode((string) file_get_contents($file)));
        } finally {
            File::delete($file);
        }
    }

    public function test_rifiuta_connessioni_non_mysql(): void
    {
        $this->expectException(RuntimeException::class);
        (new DumpDatabasePhp)->dump(sys_get_temp_dir().'/mai.sql.gz', 'sqlite');
    }
}

/** Chiama una funzione alla prima riga letta da una tabella intera. */
class LetturaSpiata extends PDOStatement
{
    public static ?Closure $durante = null;

    protected function __construct() {}

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $riga = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if (self::$durante !== null && str_starts_with($this->queryString, 'SELECT * FROM')) {
            [$fai, self::$durante] = [self::$durante, null];
            $fai();
        }

        return $riga;
    }
}
