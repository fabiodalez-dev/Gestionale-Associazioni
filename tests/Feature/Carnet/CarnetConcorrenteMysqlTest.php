<?php

namespace Tests\Feature\Carnet;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetIngresso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Socio;
use App\Services\Installer\InstallerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Check-in concorrenti con il carnet (issue #102) su un vero MySQL/MariaDB:
 * SQLite in memoria non riproduce lock e snapshot InnoDB.
 *
 * Si attiva solo con INSTALLER_TEST_MYSQL_DSN, es.
 *   INSTALLER_TEST_MYSQL_DSN="mysql://gest:gest@127.0.0.1:3306/flussi_schema_test"
 * e usa un database dedicato "<database>_carnet_conc", creato e cancellato
 * dal test. Ogni worker è un processo PHP separato che chiama
 * CheckinTesseraService::registra; un listener sulle query allarga la
 * finestra di gara dentro la transazione del check-in.
 */
class CarnetConcorrenteMysqlTest extends TestCase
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
            $this->markTestSkipped('Imposta INSTALLER_TEST_MYSQL_DSN per provare i check-in concorrenti con il carnet su MySQL.');
        }
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open non disponibile.');
        }

        $p = parse_url($dsn) ?: [];
        $database = ltrim((string) ($p['path'] ?? ''), '/').'_carnet_conc';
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
        // Le migration più recenti dello schema dell'installer (carnet compresi)
        Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);

        $this->worker = sys_get_temp_dir().'/worker_carnet_'.bin2hex(random_bytes(6)).'.php';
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

    public function test_scansioni_simultanee_dello_stesso_socio_allo_stesso_evento_scalano_un_ingresso(): void
    {
        [$associazione, $socio] = $this->socio();
        $carnet = Carnet::create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'ingressi_totali' => 10]);
        $evento = Evento::factory()->create(['associazione_id' => $associazione->id, 'richiede_carnet' => true]);

        $esiti = $this->avviaWorker($associazione->id, $socio->id, [$evento->id, $evento->id, $evento->id]);

        sort($esiti);
        $this->assertSame(['gia_registrato', 'gia_registrato', 'registrato'], $esiti);
        $this->assertSame(1, (int) $carnet->fresh()->ingressi_usati);
        $this->assertSame(1, CarnetIngresso::withoutGlobalScopes()->where('socio_id', $socio->id)->count());
    }

    public function test_scansioni_simultanee_a_eventi_diversi_non_superano_gli_ingressi_del_carnet(): void
    {
        [$associazione, $socio] = $this->socio();
        $carnet = Carnet::create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'ingressi_totali' => 2]);
        $eventi = Evento::factory()->count(3)->create(['associazione_id' => $associazione->id, 'richiede_carnet' => true]);

        $esiti = $this->avviaWorker($associazione->id, $socio->id, $eventi->pluck('id')->all());

        sort($esiti);
        $this->assertSame(['non_valido carnet_non_valido', 'registrato', 'registrato'], $esiti);
        $this->assertSame(2, (int) $carnet->fresh()->ingressi_usati);
        $this->assertSame(2, CarnetIngresso::withoutGlobalScopes()->where('socio_id', $socio->id)->count());
        // Il socio rifiutato non risulta presente
        $this->assertSame(2, EventoPartecipante::withoutGlobalScopes()->where('socio_id', $socio->id)->count());
    }

    /** @return array{0: Associazione, 1: Socio} */
    private function socio(): array
    {
        $associazione = Associazione::factory()->asd()->create();
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO]);

        return [$associazione, $socio];
    }

    /**
     * Un worker per evento, con partenza sincronizzata; ognuno stampa
     * l'esito del check-in (più il codice del rifiuto).
     *
     * @param  list<string>  $eventi
     * @return list<string>
     */
    private function avviaWorker(string $associazioneId, string $socioId, array $eventi): array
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
        foreach ($eventi as $eventoId) {
            $comando = [PHP_BINARY, $this->worker, base_path(), $eventoId, $socioId, $associazioneId, $avvio];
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
[, $base, $eventoId, $socioId, $associazioneId, $avvio] = $argv;
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Finestra di gara allargata dentro la transazione: dopo la scrittura della
// partecipazione e dopo il lock dei carnet del socio
Illuminate\Support\Facades\DB::listen(function ($query): void {
    $sql = strtolower($query->sql);
    if (str_starts_with($sql, 'insert into `eventi_partecipanti`')
        || (str_contains($sql, 'from `carnet`') && str_contains($sql, 'for update'))) {
        usleep(400000);
    }
});

while (microtime(true) < (float) $avvio) {
    usleep(1000);
}

try {
    $evento = App\Models\Evento::query()->findOrFail($eventoId);
    $esito = app(App\Services\Tessere\CheckinTesseraService::class)
        ->registra($evento, ['socio_id' => $socioId], null, $associazioneId);
    echo $esito->esito.(isset($esito->corpo['code']) ? ' '.$esito->corpo['code'] : '');
} catch (Throwable $e) {
    echo 'ERR '.get_class($e).': '.substr($e->getMessage(), 0, 200);
}
PHP;
    }
}
