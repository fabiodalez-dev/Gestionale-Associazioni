<?php

namespace Tests\Feature\Backup;

use App\Models\Associazione;
use App\Models\EsecuzioneBackup;
use App\Models\Utente;
use App\Services\Backup\ArchiviBackup;
use App\Services\Update\DumpDatabasePhp;
use App\Support\SpazioDisco;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Console\CacheCommandMutex;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Mockery\MockInterface;
use RuntimeException;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Tests\TestCase;
use ZipArchive;

/** Pagina dei backup: richiesta, esito, scarico protetto e avviso in dashboard. */
class PaginaBackupTest extends TestCase
{
    use RefreshDatabase;

    private const CONFERMA = ['password' => 'Password-di-prova-1', 'codice' => '123456'];

    private Utente $super;

    private string $cartella;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')->andReturnUsing(fn (string $segreto, string $codice): bool => $codice === '123456'));
        $this->super = Utente::factory()->superAdmin()->create(['password_hash' => 'Password-di-prova-1']);
        $this->super->forceFill(['two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();

        $this->cartella = sys_get_temp_dir().'/backup_'.uniqid();
        File::ensureDirectoryExists($this->cartella.'/sorgente');
        File::put($this->cartella.'/sorgente/documento.txt', 'contenuto');
        config([
            'installer.lock_file' => $this->cartella.'/non-installato.lock',
            'backup.backup.name' => 'Prova',
            'backup.backup.password' => 'segreta',
            'backup.backup.temporary_directory' => $this->cartella.'/temp',
            'backup.backup.source.files.include' => [$this->cartella.'/sorgente'],
            'backup.backup.source.files.exclude' => [],
            // mysqldump che non c'è, come su molti hosting condivisi
            'backup.backup.source.databases' => ['mysql'],
            'database.connections.mysql.database' => DB::connection()->getDatabaseName(),
            'database.connections.mysql.dump' => ['dump_binary_path' => '/cartella-che-non-esiste'],
        ]);
        // Il comando ha già letto la configurazione dell'avvio
        $this->app->forgetInstance(Config::class);
        $this->app->make(Kernel::class)->setArtisan(null);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cartella);
        parent::tearDown();
    }

    private function archivio(string $nome, int $giorniFa = 0): void
    {
        Storage::disk('local')->put('Prova/'.$nome, 'archivio');
        touch(Storage::disk('local')->path('Prova/'.$nome), now()->subDays($giorniFa)->getTimestamp());
    }

    public function test_dalla_richiesta_all_archivio_cifrato_anche_senza_mysqldump(): void
    {
        $this->mock(DumpDatabasePhp::class, fn (MockInterface $m) => $m->shouldReceive('dump')->once()->andReturnUsing(function (string $file): string {
            file_put_contents($file, gzencode('-- tabelle'));

            return $file;
        }));

        $this->actingAs($this->super)->post(route('backup.store'))->assertRedirect(route('backup.index'))->assertSessionHas('success');
        // Doppio clic: resta una richiesta sola
        $this->actingAs($this->super)->post(route('backup.store'))->assertSessionHas('error');
        $riga = EsecuzioneBackup::query()->sole();
        $this->assertSame(EsecuzioneBackup::IN_CODA, $riga->stato);
        $this->assertSame([], Storage::disk('local')->files('Prova'), 'La richiesta web non fa il backup');
        $this->actingAs($this->super)->get(route('backup.index'))->assertOk()->assertSee('Backup in coda');

        Artisan::call('backup:richiesto');

        $riga->refresh();
        $this->assertSame(EsecuzioneBackup::RIUSCITO, $riga->stato, (string) $riga->errore);
        $this->assertSame($this->super->id, $riga->utente_id);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path('Prova/'.$riga->file)));
        $nomi = array_map(fn (int $i): string => (string) $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $this->assertNotEmpty(preg_grep('#^db-dumps/mysql-.*\.sql\.gz$#', $nomi), 'Il database è nell\'archivio');
        $documento = array_values((array) preg_grep('#documento\.txt$#', $nomi))[0];
        $this->assertFalse($zip->getFromName($documento), 'Senza password non si legge');
        $zip->setPassword('segreta');
        $this->assertSame('contenuto', $zip->getFromName($documento));
        $zip->close();

        $this->actingAs($this->super)->get(route('backup.index'))->assertOk()->assertSee($riga->file)->assertSee('Riuscito')->assertDontSee('Backup in coda');

        // Questo non manda email, ma nello stesso processo il prossimo pianificato sì
        Notification::fake();
        event(new BackupWasSuccessful('local', 'Prova'));
        Notification::assertSentTimes(BackupWasSuccessfulNotification::class, 1);
    }

    public function test_un_backup_fallito_per_caso_si_riprova_una_volta(): void
    {
        $volte = 0;
        $this->mock(DumpDatabasePhp::class, fn (MockInterface $m) => $m->shouldReceive('dump')->twice()->andReturnUsing(function (string $file) use (&$volte): string {
            if (++$volte === 1) {
                throw new RuntimeException('Un file è sparito');
            }
            file_put_contents($file, gzencode('-- tabelle'));

            return $file;
        }));
        $this->actingAs($this->super)->post(route('backup.store'));
        Artisan::call('backup:richiesto');
        $this->assertSame(EsecuzioneBackup::RIUSCITO, EsecuzioneBackup::query()->sole()->stato);
        $this->assertCount(1, Storage::disk('local')->files('Prova'));
    }

    public function test_un_backup_non_riuscito_resta_scritto_con_il_motivo(): void
    {
        $this->mock(DumpDatabasePhp::class, fn (MockInterface $m) => $m->shouldReceive('dump')->andThrow(new RuntimeException('Spazio esaurito sul disco')));
        $this->actingAs($this->super)->post(route('backup.store'));

        Artisan::call('backup:richiesto');

        $riga = EsecuzioneBackup::query()->sole();
        $this->assertSame(EsecuzioneBackup::FALLITO, $riga->stato);
        $this->assertStringContainsString('Spazio esaurito', (string) $riga->errore);
        $this->assertSame([], Storage::disk('local')->files('Prova'));
        $this->actingAs($this->super)->get(route('backup.index'))->assertSee('Non riuscito')->assertSee('Spazio esaurito sul disco');
        // Si può richiedere di nuovo
        $this->actingAs($this->super)->post(route('backup.store'))->assertSessionHas('success');
    }

    public function test_se_ne_gira_gia_uno_la_richiesta_aspetta(): void
    {
        $this->actingAs($this->super)->post(route('backup.store'));
        $comando = Artisan::all()['backup:run'];
        $this->app->make(CacheCommandMutex::class)->create($comando);

        Artisan::call('backup:richiesto');

        $this->assertSame(EsecuzioneBackup::IN_CODA, EsecuzioneBackup::query()->sole()->stato);
    }

    public function test_un_backup_interrotto_non_blocca_per_sempre(): void
    {
        $morto = EsecuzioneBackup::query()->create(['stato' => EsecuzioneBackup::IN_CORSO, 'iniziato_il' => now()->subHours(5)]);
        $this->actingAs($this->super)->get(route('backup.index'))->assertOk()->assertSee('Backup in corso dalle')->assertDontSee('action="'.route('backup.store').'"', false);

        // Il pulsante torna da sé, senza dover chiedere un altro backup
        $morto->update(['iniziato_il' => now()->subHours(7)]);
        $this->get(route('backup.index'))->assertOk()->assertSee('action="'.route('backup.store').'"', false)->assertSee('Interrotto');
        $this->assertSame(EsecuzioneBackup::FALLITO, $morto->refresh()->stato);
        $this->post(route('backup.store'))->assertSessionHas('success');
    }

    public function test_se_il_cron_si_ferma_con_un_backup_in_coda_la_pagina_lo_dice(): void
    {
        EsecuzioneBackup::query()->create(['stato' => EsecuzioneBackup::IN_CODA]);
        $this->actingAs($this->super)->get(route('backup.index'))->assertSee('parte entro un minuto o due');

        File::put($this->cartella.'/non-installato.lock', '');
        $this->get(route('backup.index'))->assertSee('non risulta attivo')->assertDontSee('parte entro un minuto o due');
    }

    public function test_un_archivio_con_il_solo_database_si_riconosce_anche_senza_il_nome(): void
    {
        foreach (['2027-01-04-02-00-00' => ['db-dumps/mysql-prova.sql'], '2027-01-03-02-00-00' => ['db-dumps/mysql-prova.sql', 'storage/app/logo.png']] as $nome => $file) {
            Storage::disk('local')->makeDirectory('Prova');
            $zip = new ZipArchive;
            $zip->open(Storage::disk('local')->path("Prova/{$nome}.zip"), ZipArchive::CREATE);
            array_map(fn (string $f): bool => $zip->addFromString($f, 'x'), $file);
            $zip->close();
        }

        $completi = array_column($this->app->make(ArchiviBackup::class)->elenco(), 'completo', 'nome');
        $this->assertFalse($completi['2027-01-04-02-00-00.zip']);
        $this->assertTrue($completi['2027-01-03-02-00-00.zip']);
    }

    public function test_la_pagina_avvisa_se_il_prossimo_backup_non_ci_sta(): void
    {
        $this->mock(ArchiviBackup::class, fn (MockInterface $m) => $m->shouldReceive(['storia' => [], 'avviso' => null, 'elenco' => [
            ['nome' => 'ieri.zip', 'percorso' => 'Prova/ieri.zip', 'byte' => 100 * 1024 * 1024, 'data' => CarbonImmutable::now(), 'completo' => true],
            ['nome' => 'solo-database.zip', 'percorso' => 'Prova/solo-database.zip', 'byte' => 900 * 1024 * 1024, 'data' => CarbonImmutable::now(), 'completo' => false],
        ]]));
        // Serve il doppio dell'archivio completo più grande; null: l'hosting non dice quanto è libero
        $this->mock(SpazioDisco::class, fn (MockInterface $m) => $m->shouldReceive('libero')->andReturn(150.0 * 1024 * 1024, 200.0 * 1024 * 1024, null));
        $pagina = fn (): TestResponse => $this->actingAs($this->super)->get(route('backup.index'))->assertOk();
        $pagina()->assertSee('data-testid="poco-spazio"', false)->assertSee('150.0 MB')->assertSee('200.0 MB');
        $pagina()->assertDontSee('data-testid="poco-spazio"', false);
        $pagina()->assertDontSee('data-testid="poco-spazio"', false);
    }

    public function test_senza_cron_la_richiesta_viene_rifiutata(): void
    {
        File::put($this->cartella.'/non-installato.lock', '');

        $this->actingAs($this->super)->post(route('backup.store'))->assertSessionHas('error');

        $this->assertDatabaseCount('esecuzioni_backup', 0);
        $this->actingAs($this->super)->get(route('backup.index'))->assertSee('non risulta attivo');
    }

    public function test_il_backup_pianificato_lascia_una_riga_e_la_posta_rotta_non_lo_fa_fallire(): void
    {
        $this->archivio('2027-01-01-02-00-00.zip');
        event(new BackupWasSuccessful('local', 'Prova'));
        event(new BackupHasFailed(new Exception('Connection refused')));

        $riga = EsecuzioneBackup::query()->sole();
        $this->assertSame(EsecuzioneBackup::RIUSCITO, $riga->stato);
        $this->assertSame('2027-01-01-02-00-00.zip', $riga->file);
        $this->assertStringContainsString('email non è partito', (string) $riga->errore);
    }

    public function test_si_scarica_solo_con_password_e_codice_e_resta_nel_registro(): void
    {
        $this->archivio('2027-01-01-02-00-00.zip');
        $file = ['file' => '2027-01-01-02-00-00.zip'];

        $this->actingAs($this->super)->post(route('backup.scarica'), $file)->assertSessionHasErrors(['password', 'codice']);
        $this->actingAs($this->super)->post(route('backup.scarica'), $file + ['codice' => '000000'] + self::CONFERMA)->assertSessionHasErrors('codice');
        $this->actingAs($this->super)->post(route('backup.scarica'), $file + ['password' => 'sbagliata'] + self::CONFERMA)->assertSessionHasErrors('codice');
        $this->actingAs($this->super)->post(route('backup.scarica'), ['file' => '../../.env'] + self::CONFERMA)->assertSessionHasErrors('file');
        $this->assertDatabaseMissing('activity_log', ['description' => 'Backup scaricato']);

        $this->actingAs($this->super)->post(route('backup.scarica'), $file + self::CONFERMA)->assertOk()->assertDownload('2027-01-01-02-00-00.zip');
        $this->assertDatabaseHas('activity_log', ['description' => 'Backup scaricato', 'causer_id' => $this->super->id]);
    }

    public function test_senza_verifica_in_due_passaggi_non_si_scarica(): void
    {
        $this->archivio('2027-01-01-02-00-00.zip');
        $this->super->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        $this->actingAs($this->super)->post(route('backup.scarica'), ['file' => '2027-01-01-02-00-00.zip'] + self::CONFERMA)->assertSessionHasErrors('codice');
    }

    public function test_solo_il_super_admin(): void
    {
        $this->get(route('backup.index'))->assertRedirect(route('login'));
        $associazione = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);

        $this->actingAs($admin)->withSession(['associazione_id' => $associazione->id]);
        $this->get(route('backup.index'))->assertForbidden();
        $this->post(route('backup.store'))->assertForbidden();
        $this->post(route('backup.scarica'), ['file' => 'x'] + self::CONFERMA)->assertForbidden();
        $this->assertDatabaseCount('esecuzioni_backup', 0);
    }

    public function test_la_dashboard_avvisa_dopo_tre_giorni_senza_un_backup_completo(): void
    {
        $archivi = $this->app->make(ArchiviBackup::class);
        $this->assertNull($archivi->avviso(), 'Senza installazione nessun falso allarme');

        File::put($this->cartella.'/non-installato.lock', '');
        touch($this->cartella.'/non-installato.lock', now()->subDays(4)->getTimestamp());
        $this->assertStringContainsString('nessun backup', (string) $archivi->avviso());

        $this->archivio('2027-01-01-02-00-00.zip', 4);
        // Quello fatto prima di un aggiornamento non ha i file caricati: non basta
        $this->archivio('2027-01-04-02-00-00-solo-database.zip');
        $this->actingAs($this->super)->get(route('dashboard'))->assertOk()->assertSee('data-testid="avviso-backup"', false);

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->actingAs($admin)->withSession(['associazione_id' => $admin->associazione_id])->get(route('dashboard'))->assertOk()->assertDontSee('data-testid="avviso-backup"', false);

        $this->archivio('2027-01-05-02-00-00.zip', 1);
        $this->assertNull($archivi->avviso());
    }
}
