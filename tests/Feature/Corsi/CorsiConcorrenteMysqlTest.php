<?php

namespace Tests\Feature\Corsi;

use App\Models\Associazione;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\PianoCorso;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Installer\InstallerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Iscrizioni concorrenti a un corso (#111) su un vero MySQL/MariaDB:
 * SQLite in memoria non riproduce i lock InnoDB.
 *
 * Si attiva solo con INSTALLER_TEST_MYSQL_DSN, es.
 *   INSTALLER_TEST_MYSQL_DSN="mysql://gest:gest@127.0.0.1:3306/flussi_schema_test"
 * e usa un database dedicato "<database>_corsi_conc", creato e cancellato
 * dal test. Ogni worker è un processo PHP separato che chiama
 * IscrizioneCorsoService::iscrivi; un listener sulle query allarga la
 * finestra di gara dentro la transazione dell'iscrizione.
 */
class CorsiConcorrenteMysqlTest extends TestCase
{
    /** @var array{host: string, port: int, database: string, username: string, password: string} */
    private array $cfg;

    private PDO $server;

    private string $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = (string) env('INSTALLER_TEST_MYSQL_DSN', '');
        if ($dsn === '') {
            $this->markTestSkipped('Imposta INSTALLER_TEST_MYSQL_DSN per provare le iscrizioni concorrenti ai corsi su MySQL.');
        }
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open non disponibile.');
        }

        $p = parse_url($dsn) ?: [];
        $database = ltrim((string) ($p['path'] ?? ''), '/').'_corsi_conc';
        $this->assertStringContainsString('test', $database, 'Per sicurezza il database di prova contiene "test" nel nome');

        $this->cfg = [
            'host' => $p['host'] ?? '127.0.0.1', 'port' => (int) ($p['port'] ?? 3306), 'database' => $database,
            'username' => urldecode($p['user'] ?? 'root'), 'password' => urldecode($p['pass'] ?? ''),
        ];
        $this->server = new PDO(sprintf('mysql:host=%s;port=%d', $this->cfg['host'], $this->cfg['port']), $this->cfg['username'], $this->cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->server->exec("DROP DATABASE IF EXISTS `{$database}`");
        $this->server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        app(InstallerService::class)->installaSchema($this->cfg);
        config(['database.default' => 'mysql']);
        DB::purge('mysql');
        Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);

        $this->worker = sys_get_temp_dir().'/worker_corsi_'.bin2hex(random_bytes(6)).'.php';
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

    public function test_iscrizioni_simultanee_non_superano_i_posti(): void
    {
        [$corso, $piano] = $this->corso(2);
        $soci = Socio::factory()->count(4)->create(['associazione_id' => $corso->associazione_id]);

        $esiti = $this->avviaWorker($corso, $piano, $soci->pluck('id')->all());

        sort($esiti);
        $this->assertSame(['esauriti', 'esauriti', 'iscritto', 'iscritto'], $esiti);
        $this->assertSame(2, IscrizioneCorso::withoutGlobalScopes()->where('corso_id', $corso->id)->count());
        $this->assertSame(2, Quota::withoutGlobalScopes()->whereNotNull('corso_iscrizione_id')->count());
    }

    public function test_lo_stesso_socio_iscritto_in_parallelo_entra_una_volta(): void
    {
        [$corso, $piano] = $this->corso(null);
        $socio = Socio::factory()->create(['associazione_id' => $corso->associazione_id]);

        $esiti = $this->avviaWorker($corso, $piano, [$socio->id, $socio->id, $socio->id]);

        sort($esiti);
        $this->assertSame(['gia_iscritto', 'gia_iscritto', 'iscritto'], $esiti);
        $this->assertSame(1, IscrizioneCorso::withoutGlobalScopes()->where('socio_id', $socio->id)->count());
    }

    /** @return array{0: Corso, 1: PianoCorso} */
    private function corso(?int $posti): array
    {
        $associazione = Associazione::factory()->create();
        $corso = Corso::factory()->create([
            'associazione_id' => $associazione->id,
            'posti_massimi' => $posti,
            'data_inizio' => now()->startOfMonth()->toDateString(),
            'data_fine' => now()->addMonths(6)->toDateString(),
        ]);
        $piano = PianoCorso::factory()->create([
            'associazione_id' => $associazione->id,
            'corso_id' => $corso->id,
            'tipo' => PianoCorso::TIPO_STAGIONALE,
            'importo' => '100.00',
        ]);

        return [$corso, $piano];
    }

    /**
     * Un worker per socio, con partenza sincronizzata; ognuno stampa
     * l'esito dell'iscrizione.
     *
     * @param  list<string>  $soci
     * @return list<string>
     */
    private function avviaWorker(Corso $corso, PianoCorso $piano, array $soci): array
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
            'CACHE_STORE' => 'array',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ]);

        $avvio = (string) (microtime(true) + 3);
        $processi = [];
        $output = [];
        foreach ($soci as $socioId) {
            $comando = [PHP_BINARY, $this->worker, base_path(), $corso->id, $piano->id, $socioId, $avvio];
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
        return <<<'PHP'
<?php
[, $base, $corsoId, $pianoId, $socioId, $avvio] = $argv;
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Finestra di gara allargata dentro la transazione: dopo il conteggio dei
// posti e dopo la scrittura dell'iscrizione
Illuminate\Support\Facades\DB::listen(function ($query): void {
    $sql = strtolower($query->sql);
    if (str_starts_with($sql, 'insert into `corsi_iscrizioni`')
        || (str_contains($sql, 'from `corsi_iscrizioni`') && str_contains($sql, 'count('))) {
        usleep(400000);
    }
});

while (microtime(true) < (float) $avvio) {
    usleep(1000);
}

try {
    $corso = App\Models\Corso::query()->findOrFail($corsoId);
    $piano = App\Models\PianoCorso::query()->findOrFail($pianoId);
    $socio = App\Models\Socio::query()->findOrFail($socioId);
    app(App\Services\Corsi\IscrizioneCorsoService::class)->iscrivi($corso, $socio, $piano, now());
    echo 'iscritto';
} catch (App\Services\Corsi\IscrizioneCorsoException $e) {
    echo str_starts_with($e->getMessage(), 'Posti esauriti') ? 'esauriti' : (str_contains($e->getMessage(), 'già iscritto') ? 'gia_iscritto' : 'altro: '.$e->getMessage());
} catch (Throwable $e) {
    echo 'ERR '.get_class($e).': '.substr($e->getMessage(), 0, 200);
}
PHP;
    }
}
