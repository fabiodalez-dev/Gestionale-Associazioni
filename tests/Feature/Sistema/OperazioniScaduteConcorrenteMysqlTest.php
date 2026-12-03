<?php

namespace Tests\Feature\Sistema;

use App\Services\Installer\InstallerService;
use App\Services\Sistema\CronDiRiserva;
use App\Support\LockNominato;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Attività programmate recuperate dal web (#68) con due richieste
 * contemporanee su un vero MariaDB/MySQL: il lock con nome (GET_LOCK) deve
 * far eseguire ogni attività una volta sola.
 *
 * Si attiva solo con INSTALLER_TEST_MYSQL_DSN, es.
 *   INSTALLER_TEST_MYSQL_DSN="mysql://gest:gest@127.0.0.1:3306/flussi_schema_test"
 * e usa un database dedicato "<database>_cron_conc", creato e cancellato dal
 * test. Ogni worker è un processo PHP separato con la cache sul database
 * (condivisa, come in produzione) che chiama CronDiRiserva::esegui.
 */
class OperazioniScaduteConcorrenteMysqlTest extends TestCase
{
    private const ATTIVITA = 'prova-concorrente';

    /** @var array{host: string, port: int, database: string, username: string, password: string} */
    private array $cfg;

    private PDO $server;

    private string $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = (string) env('INSTALLER_TEST_MYSQL_DSN', '');
        if ($dsn === '') {
            $this->markTestSkipped('Imposta INSTALLER_TEST_MYSQL_DSN per provare il recupero concorrente su MySQL.');
        }
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open non disponibile.');
        }

        $p = parse_url($dsn) ?: [];
        $database = ltrim((string) ($p['path'] ?? ''), '/').'_cron_conc';
        $this->assertStringContainsString('test', $database, 'Per sicurezza il database di prova contiene "test" nel nome');

        $this->cfg = [
            'host' => $p['host'] ?? '127.0.0.1', 'port' => (int) ($p['port'] ?? 3306), 'database' => $database,
            'username' => urldecode($p['user'] ?? 'root'), 'password' => urldecode($p['pass'] ?? ''),
        ];
        $this->server = new PDO(sprintf('mysql:host=%s;port=%d', $this->cfg['host'], $this->cfg['port']), $this->cfg['username'], $this->cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->server->exec("DROP DATABASE IF EXISTS `{$database}`");
        $this->server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        app(InstallerService::class)->installaSchema($this->cfg);
        config(['database.default' => 'mysql', 'cache.default' => 'database']);
        DB::purge('mysql');
        Cache::forgetDriver('database');

        DB::statement('CREATE TABLE esecuzioni_prova (id INT AUTO_INCREMENT PRIMARY KEY, pid INT NOT NULL)');

        $this->worker = sys_get_temp_dir().'/worker_cron_'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($this->worker, $this->sorgenteWorker());
    }

    protected function tearDown(): void
    {
        if (isset($this->worker) && is_file($this->worker)) {
            @unlink($this->worker);
        }
        if (isset($this->server)) {
            DB::purge('mysql');
            $this->server->exec("DROP DATABASE IF EXISTS `{$this->cfg['database']}`");
        }
        parent::tearDown();
    }

    public function test_due_richieste_contemporanee_eseguono_l_attivita_una_volta_sola(): void
    {
        // Attività giornaliera: la richiesta successiva non la ritrova dovuta
        // anche se cade nel minuto dopo (con everyMinute il test dipendeva dai tempi)
        $this->segnaUltimoGiro(now()->subDays(2)->getTimestamp());

        $esiti = $this->avviaWorker(['esegui', 'esegui']);

        sort($esiti);
        $this->assertSame(['["'.self::ATTIVITA.'"]', '[]'], $esiti, 'Uno esegue, l\'altro trova il lock occupato');
        $this->assertSame(1, DB::table('esecuzioni_prova')->count());

        // Richiesta successiva: l'ultimo giro è condiviso, niente da recuperare
        $this->assertSame(['[]'], $this->avviaWorker(['esegui']));
        $this->assertSame(1, DB::table('esecuzioni_prova')->count());
    }

    public function test_il_lock_con_nome_e_quello_di_mysql_e_si_libera_alla_fine(): void
    {
        $nome = $this->cfg['database'].':cron-di-riserva';
        $this->assertSame(1, (int) DB::selectOne('SELECT GET_LOCK(?, 0) AS ok', [$nome])->ok);

        try {
            // Con il lock tenuto da questa sessione il worker rinuncia subito
            $this->assertSame(['[]'], $this->avviaWorker(['esegui']));
            $this->assertSame(0, DB::table('esecuzioni_prova')->count());
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS ok', [$nome]);
        }

        $eseguito = false;
        $this->assertTrue(LockNominato::tenta('cron-di-riserva', function () use ($nome, &$eseguito): void {
            $eseguito = true;
            $this->assertSame(0, (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS libero', [$nome])->libero);
        }));
        $this->assertTrue($eseguito);
        $this->assertSame(1, (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS libero', [$nome])->libero, 'Rilasciato nel finally');
    }

    private function segnaUltimoGiro(int $timestamp): void
    {
        $evento = (new Schedule)->call(fn () => null)->daily()->name(self::ATTIVITA);
        Cache::store('database')->forever(CronDiRiserva::chiaveUltimoGiro($evento), $timestamp);
    }

    /**
     * Avvia i worker con partenza sincronizzata e ne raccoglie l'esito
     * (JSON delle attività eseguite, oppure ERR con il messaggio).
     *
     * @param  list<string>  $modi
     * @return list<string>
     */
    private function avviaWorker(array $modi): array
    {
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'DB_HOST' => $this->cfg['host'],
            'DB_PORT' => (string) $this->cfg['port'],
            'DB_DATABASE' => $this->cfg['database'],
            'DB_USERNAME' => $this->cfg['username'],
            'DB_PASSWORD' => $this->cfg['password'],
            'CACHE_STORE' => 'database',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ]);

        $avvio = (string) (microtime(true) + 3);
        $processi = [];
        $output = [];
        foreach ($modi as $modo) {
            $comando = [PHP_BINARY, $this->worker, base_path(), $modo, $avvio];
            $processi[] = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe, base_path(), $env) ?: null;
            $output[] = $pipe;
        }

        $esiti = [];
        foreach ($processi as $i => $processo) {
            $this->assertNotNull($processo, 'Worker non avviato');
            $stdout = trim((string) stream_get_contents($output[$i][1]));
            $stderr = trim((string) stream_get_contents($output[$i][2]));
            proc_close($processo);
            $esiti[] = $stdout !== '' ? $stdout : 'ERR '.$stderr;
        }

        return $esiti;
    }

    private function sorgenteWorker(): string
    {
        $attivita = self::ATTIVITA;

        return <<<PHP
<?php
[, \$base, \$modo, \$avvio] = \$argv;
require \$base.'/vendor/autoload.php';
\$app = require \$base.'/bootstrap/app.php';
\$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Al posto di routes/console.php una sola attività, che tiene il lock
// abbastanza a lungo perché l'altro worker arrivi mentre è in corso
\$schedule = new Illuminate\Console\Scheduling\Schedule;
\$app->instance(Illuminate\Console\Scheduling\Schedule::class, \$schedule);
\$schedule->call(function (): void {
    Illuminate\Support\Facades\DB::table('esecuzioni_prova')->insert(['pid' => getmypid()]);
    usleep(1000000);
})->daily()->name('{$attivita}');

while (microtime(true) < (float) \$avvio) {
    usleep(1000);
}

try {
    echo json_encode(app(App\Services\Sistema\CronDiRiserva::class)->esegui());
} catch (Throwable \$e) {
    echo 'ERR '.get_class(\$e).': '.substr(\$e->getMessage(), 0, 200);
}
PHP;
    }
}
