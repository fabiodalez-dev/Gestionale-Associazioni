<?php

namespace Tests\Feature\Sistema;

use App\Models\Associazione;
use App\Models\Utente;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Spatie\DbDumper\Databases\MySql;
use Tests\TestCase;

/** #414 — impostazioni che tengono in piedi backup, cookie e chiavi. */
class ConfigurazioneStabilitaTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysqldump_non_blocca_chi_scrive(): void
    {
        foreach (['mysql', 'mariadb'] as $connessione) {
            $dumper = DbDumperFactory::createFromConnection($connessione);
            $this->assertInstanceOf(MySql::class, $dumper);
            $this->assertStringContainsString('--single-transaction', $dumper->getDumpCommand('/tmp/dump.sql', '/tmp/credenziali'), $connessione);
        }
        $this->assertTrue(config('backup.backup.verify_backup'));
        $this->assertSame(2, config('backup.backup.tries'));
    }

    /** @return array<string, array{string, string, string|null, bool|null}> */
    public static function ambienti(): array
    {
        return [
            'produzione https' => ['production', 'https://soci.example.org', null, true],
            'produzione http' => ['production', 'http://soci.example.org', null, null],
            'sviluppo https' => ['local', 'https://soci.example.org', null, null],
            'chi lo scrive nel .env decide' => ['production', 'https://soci.example.org', 'false', false],
        ];
    }

    #[DataProvider('ambienti')]
    public function test_cookie_di_sessione_solo_in_https(string $ambiente, string $indirizzo, ?string $scelto, ?bool $atteso): void
    {
        $prima = [];
        $archivio = Env::getRepository();
        foreach (['APP_ENV' => $ambiente, 'APP_URL' => $indirizzo, 'SESSION_SECURE_COOKIE' => $scelto] as $nome => $valore) {
            $prima[$nome] = $archivio->get($nome);
            $valore === null ? $archivio->clear($nome) : $archivio->set($nome, $valore);
        }
        try {
            $this->assertSame($atteso, (require config_path('session.php'))['secure']);
        } finally {
            foreach ($prima as $nome => $valore) {
                $valore === null ? $archivio->clear($nome) : $archivio->set($nome, $valore);
            }
        }
    }

    public function test_le_chiavi_scadute_si_cancellano_ogni_giorno(): void
    {
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()]);
        $scaduta = $utente->createToken('vecchia', ['*'], now()->subDays(2))->accessToken;
        $appena = $utente->createToken('di stamattina', ['*'], now()->subHour())->accessToken;
        $senzaScadenza = $utente->createToken('fissa')->accessToken;

        $this->assertCount(1, array_filter(app(Schedule::class)->events(), fn (Event $e): bool => str_contains((string) $e->command, 'sanctum:prune-expired')));
        Artisan::call('sanctum:prune-expired');
        $this->assertNull($scaduta->fresh());
        $this->assertNotNull($appena->fresh());
        $this->assertNotNull($senzaScadenza->fresh());
    }
}
