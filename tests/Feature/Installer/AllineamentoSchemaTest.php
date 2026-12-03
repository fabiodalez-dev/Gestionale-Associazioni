<?php

namespace Tests\Feature\Installer;

use App\Health\SchemaAllineatoCheck;
use App\Models\Utente;
use App\Services\Installer\AllineamentoSchemaService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Health\Enums\Status;
use Tests\TestCase;

/**
 * Allineamento dello schema senza MySQL: comportamento su SQLite (nessuna
 * modifica, nessun marcatore) e stati del health check letti dal marcatore.
 * La parte su MySQL/MariaDB reale è in AllineamentoSchemaMysqlTest.
 */
class AllineamentoSchemaTest extends TestCase
{
    use RefreshDatabase;

    private ?string $marcatoreOriginale = null;

    protected function setUp(): void
    {
        parent::setUp();

        $file = AllineamentoSchemaService::fileMarcatore();
        $this->marcatoreOriginale = is_file($file) ? (string) file_get_contents($file) : null;
        File::delete($file);
    }

    protected function tearDown(): void
    {
        $file = AllineamentoSchemaService::fileMarcatore();
        $this->marcatoreOriginale === null ? File::delete($file) : File::put($file, $this->marcatoreOriginale);

        parent::tearDown();
    }

    /** @param  array<string, mixed>  $esito */
    private function marcatore(string $versione, array $esito = []): void
    {
        File::put(AllineamentoSchemaService::fileMarcatore(), (string) json_encode([
            'versione' => $versione,
            'data' => now()->toIso8601String(),
            'esito' => $esito + ['eseguito' => true, 'lock_occupato' => false, 'motivo' => null, 'tabelle_aggiunte' => [], 'colonne_aggiunte' => [], 'errori' => []],
        ]));
    }

    public function test_su_un_database_non_mysql_non_cambia_nulla_e_non_scrive_il_marcatore(): void
    {
        $lock = sys_get_temp_dir().'/installer_test_'.uniqid().'.lock';
        File::put($lock, 'test');
        $this->beforeApplicationDestroyed(fn () => File::delete($lock));
        config(['installer.enforce_in_tests' => true, 'installer.lock_file' => $lock]);
        $this->seed(RolesSeeder::class);
        Utente::factory()->superAdmin()->create();

        $this->get('/login')->assertOk();
        $this->assertFileDoesNotExist(AllineamentoSchemaService::fileMarcatore());

        $esito = app(AllineamentoSchemaService::class)->allinea();
        $this->assertFalse($esito['eseguito']);
        $this->assertStringContainsString('MySQL', (string) $esito['motivo']);

        // Il comando registra comunque l'esito
        $this->artisan('app:allinea-schema')->assertSuccessful();
        $this->assertFileExists(AllineamentoSchemaService::fileMarcatore());
    }

    public function test_migration_in_sospeso_confronta_i_file_con_il_registro(): void
    {
        $servizio = app(AllineamentoSchemaService::class);
        $this->assertSame([], $servizio->migrationInSospeso());

        $ultima = (string) DB::table('migrations')->orderByDesc('id')->value('migration');
        DB::table('migrations')->where('migration', $ultima)->delete();

        $this->assertSame([$ultima], $servizio->migrationInSospeso());
    }

    public function test_health_check_senza_marcatore_e_warning(): void
    {
        $this->assertTrue(SchemaAllineatoCheck::new()->run()->status->equals(Status::warning()));
    }

    public function test_health_check_con_errori_fallisce_e_mette_le_aggiunte_nei_meta(): void
    {
        $this->marcatore(AllineamentoSchemaService::versioneApp(), ['colonne_aggiunte' => ['soci.note'], 'errori' => ['ALTER TABLE `x`: errore']]);

        $risultato = SchemaAllineatoCheck::new()->run();

        $this->assertTrue($risultato->status->equals(Status::failed()));
        $this->assertSame(['soci.note'], $risultato->meta['colonne_aggiunte']);
    }

    public function test_health_check_colonne_senza_i_loro_indici_e_warning(): void
    {
        $this->marcatore(AllineamentoSchemaService::versioneApp(), [
            'colonne_aggiunte' => ['soci.codice_fiscale'],
            'indici_non_applicati' => ['soci: UNIQUE KEY `soci_codice_fiscale_unique` (`codice_fiscale`)'],
        ]);

        $risultato = SchemaAllineatoCheck::new()->run();

        $this->assertTrue($risultato->status->equals(Status::warning()));
        $this->assertStringContainsString('soci_codice_fiscale_unique', $risultato->getNotificationMessage());
        $this->assertSame(['soci: UNIQUE KEY `soci_codice_fiscale_unique` (`codice_fiscale`)'], $risultato->meta['indici_non_applicati']);
    }

    public function test_health_check_versione_vecchia_e_warning_versione_attuale_e_ok(): void
    {
        $this->marcatore('0.0.1');
        $this->assertTrue(SchemaAllineatoCheck::new()->run()->status->equals(Status::warning()));

        $this->marcatore(AllineamentoSchemaService::versioneApp(), ['tabelle_aggiunte' => ['cache']]);
        $risultato = SchemaAllineatoCheck::new()->run();
        $this->assertTrue($risultato->status->equals(Status::ok()));
        $this->assertSame(['cache'], $risultato->meta['tabelle_aggiunte']);
    }
}
