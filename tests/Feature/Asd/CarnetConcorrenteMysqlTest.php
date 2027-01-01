<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Installer\InstallerService;
use App\Support\OraItaliana;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 3 — scalo del carnet al check-in con processi concorrenti
 * su un vero MariaDB/MySQL (SQLite in memoria non riproduce lock e snapshot
 * InnoDB): stessa tessera letta da due scanner insieme, due lezioni con un
 * solo ingresso rimasto, doppio storno.
 *
 * Si attiva solo con INSTALLER_TEST_MYSQL_DSN, come EmissioneConcorrenteMysqlTest,
 * e usa un database dedicato "<database>_carnet_conc", creato e cancellato
 * dal test. Ogni worker è un processo PHP separato che chiama
 * CheckinTesseraService::registra (o CarnetService::storna); un listener
 * sulle query allarga la finestra di gara dopo il lock dei carnet.
 */
class CarnetConcorrenteMysqlTest extends TestCase
{
    use ModalitaAsd;

    /** @var array{host: string, port: int, database: string, username: string, password: string} */
    private array $cfg;

    private PDO $server;

    private string $worker;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    private Tessera $tessera;

    private Corso $corso;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = (string) env('INSTALLER_TEST_MYSQL_DSN', '');
        if ($dsn === '') {
            $this->markTestSkipped('Imposta INSTALLER_TEST_MYSQL_DSN per provare lo scalo concorrente dei carnet su MySQL.');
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
        Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);

        $this->worker = sys_get_temp_dir().'/worker_carnet_'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($this->worker, $this->sorgenteWorker());

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $this->corso = Corso::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nuoto', 'stato' => 'attivo']);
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

    private function lezione(string $quando): Evento
    {
        return Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'data_evento' => $quando]);
    }

    private function carnet(int $residui): Carnet
    {
        return Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'nome' => 'Carnet',
            'ingressi_totali' => 10, 'ingressi_residui' => $residui, 'data_acquisto' => OraItaliana::oggi()->toDateString(),
        ]);
    }

    public function test_stessa_tessera_letta_insieme_da_tre_scanner_scala_una_volta(): void
    {
        $carnet = $this->carnet(10);
        $lezione = $this->lezione(now()->setTime(18, 0)->toDateTimeString());

        $esiti = $this->avviaWorker(array_fill(0, 3, ['checkin', $lezione->id]));

        sort($esiti);
        $this->assertSame(['gia_registrato', 'gia_registrato', 'registrato 9'], $esiti);
        $this->assertSame(9, $carnet->fresh()->ingressi_residui);
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', 'scalo')->count());
        $this->assertSame(1, EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $lezione->id)->count());
    }

    public function test_due_lezioni_insieme_con_un_solo_ingresso_ne_scalano_una(): void
    {
        $carnet = $this->carnet(1);
        $prima = $this->lezione(now()->setTime(17, 0)->toDateTimeString());
        $seconda = $this->lezione(now()->setTime(19, 0)->toDateTimeString());

        $esiti = $this->avviaWorker([['checkin', $prima->id], ['checkin', $seconda->id]]);

        sort($esiti);
        // Una scala l'ultimo ingresso, l'altra è registrata con l'avviso (default)
        $this->assertSame(['registrato 0', 'registrato senza_ingressi'], $esiti);
        $carnet->refresh();
        $this->assertSame(0, $carnet->ingressi_residui);
        $this->assertSame(Carnet::STATO_ESAURITO, $carnet->stato);
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', 'scalo')->count());
    }

    public function test_doppio_storno_concorrente_restituisce_un_ingresso(): void
    {
        $carnet = $this->carnet(4);
        $scalo = CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'carnet_id' => $carnet->id, 'tipo' => 'scalo', 'quantita' => -1,
        ]);

        $esiti = $this->avviaWorker([['storno', $scalo->id], ['storno', $scalo->id]]);

        $this->assertSame(['OK', 'OK'], $esiti);
        $this->assertSame(5, $carnet->fresh()->ingressi_residui);
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('storno_di_id', $scalo->id)->count());
    }

    /**
     * @param  list<array{0: string, 1: string}>  $lavori  [modo, evento o movimento]
     * @return list<string>
     */
    private function avviaWorker(array $lavori): array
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
        foreach ($lavori as [$modo, $id]) {
            $comando = [PHP_BINARY, $this->worker, base_path(), $modo, $id, $this->admin->id, $this->tessera->numero_tessera, $avvio];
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
[, $base, $modo, $id, $utenteId, $numeroTessera, $avvio] = $argv;
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Finestra di gara allargata: dopo il lock dei carnet del socio (check-in)
// o del movimento (storno), chi arriva dopo resta in attesa del lock
Illuminate\Support\Facades\DB::listen(function ($query): void {
    $sql = strtolower($query->sql);
    if (str_contains($sql, 'for update') && (str_contains($sql, '`carnet`') || str_contains($sql, '`carnet_movimenti`'))) {
        usleep(400000);
    }
});

$utente = App\Models\Utente::query()->findOrFail($utenteId);
Illuminate\Support\Facades\Auth::guard('web')->setUser($utente);

while (microtime(true) < (float) $avvio) {
    usleep(1000);
}

try {
    if ($modo === 'storno') {
        $scalo = App\Models\CarnetMovimento::query()->withoutGlobalScopes()->findOrFail($id);
        app(App\Services\Asd\CarnetService::class)->storna($scalo, $utente);
        echo 'OK';
        exit;
    }

    $evento = App\Models\Evento::query()->withoutGlobalScopes()->findOrFail($id);
    $esito = app(App\Services\Tessere\CheckinTesseraService::class)
        ->registra($evento, ['numero_tessera' => $numeroTessera], $utente->id, $utente->associazione_id, $utente);
    $corpo = $esito->corpo;
    $dettaglio = isset($corpo['carnet']) ? ' '.$corpo['carnet']['ingressi_residui'] : (! empty($corpo['avvisi']) ? ' senza_ingressi' : '');
    echo $esito->esito.$dettaglio;
} catch (Throwable $e) {
    echo 'ERR '.get_class($e).': '.substr($e->getMessage(), 0, 200);
}
PHP;
    }
}
