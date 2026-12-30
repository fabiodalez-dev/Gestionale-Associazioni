<?php

namespace Tests\Feature\Sistema;

use App\Models\Associazione;
use App\Models\EsecuzioneBackup;
use App\Models\Utente;
use App\Services\Backup\DestinatarioBackup;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Backup\Events\BackupWasSuccessful;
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
        $prima = $_SERVER;
        // env() legge prima $_SERVER; il repository di Env non cambia ciò che ha già impostato phpunit.xml
        foreach (['APP_ENV' => $ambiente, 'APP_URL' => $indirizzo, 'SESSION_SECURE_COOKIE' => $scelto] as $nome => $valore) {
            unset($_SERVER[$nome]);
            if ($valore !== null) {
                $_SERVER[$nome] = $valore;
            }
        }
        try {
            $this->assertSame($atteso, (require config_path('session.php'))['secure']);
        } finally {
            $_SERVER = $prima;
        }
    }

    public function test_la_posta_ferma_non_fa_rifare_il_backup(): void
    {
        $this->assertSame(DestinatarioBackup::class, config('backup.notifications.notifiable'));
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.transport' => 'inesistente']);
        Exceptions::fake();
        Storage::fake('local');
        // Come lo manda il comando appena salvato l'archivio: l'errore della posta non torna al comando
        event(new BackupWasSuccessful('local', 'Prova'));
        Exceptions::assertReportedCount(1);
        $riga = EsecuzioneBackup::query()->sole();
        $this->assertSame(EsecuzioneBackup::RIUSCITO, $riga->stato);
        $this->assertStringContainsString('email non è partito', (string) $riga->errore);
    }

    public function test_le_chiavi_scadute_si_cancellano_ogni_giorno(): void
    {
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()]);
        $scaduta = $utente->createToken('vecchia', ['*'], now()->subDays(2))->accessToken;
        $appena = $utente->createToken('di stamattina', ['*'], now()->subHour())->accessToken;
        $senzaScadenza = $utente->createToken('fissa')->accessToken;
        // Il limite di sistema vale solo per chi non ha una scadenza sua, come all'ingresso
        config(['sanctum.expiration' => 60 * 24 * 30]);
        $lunga = $utente->createToken('di due anni', ['*'], now()->addYear())->accessToken;
        $dimenticata = $utente->createToken('mai rinnovata')->accessToken;
        PersonalAccessToken::query()->whereKey([$lunga->id, $dimenticata->id])->update(['created_at' => now()->subDays(40)]);

        $this->assertCount(1, array_filter(app(Schedule::class)->events(), fn (Event $e): bool => str_contains((string) $e->command, 'token:pulisci')));
        $this->artisan('token:pulisci')->expectsOutput('Token scaduti cancellati: 2')->assertSuccessful();
        $this->assertNull($dimenticata->fresh());
        $this->assertNotNull($lunga->fresh());
        $this->assertNull($scaduta->fresh());
        $this->assertNotNull($appena->fresh());
        $this->assertNotNull($senzaScadenza->fresh());
    }
}
