<?php

namespace Tests\Feature\Backup;

use App\Health\BackupCheck;
use App\Models\EsecuzioneBackup;
use App\Models\SpazioBackup;
use App\Services\Backup\ArchiviBackup;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Health\Checks\Result;
use Spatie\Health\Enums\Status;
use Spatie\Health\Facades\Health;
use Tests\TestCase;

/** Voce «Backup» della pagina di salute (#333). */
class BackupCheckTest extends TestCase
{
    use RefreshDatabase;

    private string $lock;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->lock = sys_get_temp_dir().'/backup-check-'.Str::random(12).'.lock';
        config(['backup.backup.name' => 'Prova', 'installer.lock_file' => $this->lock]);
    }

    protected function tearDown(): void
    {
        File::delete($this->lock);
        parent::tearDown();
    }

    private function archivio(int $oreFa, string $suffisso = ''): string
    {
        $nome = now()->subHours($oreFa)->format('Y-m-d-H-i-s').$suffisso.'.zip';
        Storage::disk('local')->put('Prova/'.$nome, 'archivio');
        touch(Storage::disk('local')->path('Prova/'.$nome), now()->subHours($oreFa)->getTimestamp());

        return $nome;
    }

    /** @param array<string, mixed> $altro */
    private function esecuzione(string $stato, int $oreFa, array $altro = []): void
    {
        EsecuzioneBackup::query()->create(['stato' => $stato, 'finito_il' => now()->subHours($oreFa)] + $altro);
    }

    private function controlla(Status $atteso): Result
    {
        $risultato = BackupCheck::new()->run();
        $this->assertSame($atteso->value, $risultato->status->value, $risultato->getNotificationMessage());

        return $risultato;
    }

    public function test_backup_esterno_salta_il_controllo_e_nasconde_l_avviso_di_archivio_mancante(): void
    {
        config(['backup.pianificato_attivo' => false]);

        $this->controlla(Status::skipped());
        $this->assertNull(app(ArchiviBackup::class)->avviso());
    }

    public function test_solo_i_backup_pianificati_seguono_l_opzione(): void
    {
        $eventi = app(Schedule::class)->events();

        foreach (['backup:clean', 'backup:run --isolated', 'backup:monitor'] as $comando) {
            $evento = collect($eventi)->sole(fn ($evento) => str_ends_with($evento->command ?? '', $comando));

            config(['backup.pianificato_attivo' => true]);
            $this->assertTrue($evento->filtersPass(app()));

            config(['backup.pianificato_attivo' => false]);
            $this->assertFalse($evento->filtersPass(app()));
        }
    }

    public function test_e_tra_i_controlli_della_pagina_di_salute(): void
    {
        $this->assertCount(1, Health::registeredChecks()->filter(fn ($c) => $c instanceof BackupCheck));
    }

    public function test_installazione_appena_fatta(): void
    {
        File::put($this->lock, '');

        $this->assertSame('nessuno', $this->controlla(Status::ok())->getShortSummary());
        $this->assertNull(app(ArchiviBackup::class)->ultimoCompleto());
    }

    public function test_mai_un_backup_dopo_tre_giorni(): void
    {
        File::put($this->lock, '');
        touch($this->lock, now()->subDays(4)->getTimestamp());

        $this->controlla(Status::failed());
    }

    public function test_backup_recente_riuscito(): void
    {
        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 10, ['file' => $this->archivio(10)]);

        $risultato = $this->controlla(Status::ok());
        $this->assertStringStartsWith(now()->subHours(10)->format('Y-m-d\TH:i'), (string) $risultato->meta['ultimo_completo']);
    }

    public function test_oltre_48_ore_avvisa_e_oltre_tre_giorni_e_un_errore(): void
    {
        $this->archivio(47);
        $this->controlla(Status::ok());

        $this->travel(2)->hours();
        $this->assertStringContainsString('48 ore', $this->controlla(Status::warning())->getNotificationMessage());

        $this->travel(24)->hours();
        $this->controlla(Status::failed());
    }

    public function test_l_ultimo_fallito_avvisa_senza_dire_il_motivo(): void
    {
        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 20, ['file' => $this->archivio(20)]);
        $this->esecuzione(EsecuzioneBackup::FALLITO, 2, ['errore' => 'Percorso /var/www/segreto non leggibile']);

        $risultato = $this->controlla(Status::warning());

        $this->assertStringNotContainsString('segreto', (string) json_encode([$risultato->getNotificationMessage(), $risultato->getShortSummary(), $risultato->meta]));
    }

    public function test_il_solo_database_non_nasconde_il_fallimento(): void
    {
        $this->archivio(20);
        $this->esecuzione(EsecuzioneBackup::FALLITO, 5);
        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 1, ['file' => $this->archivio(1, '-solo-database')]);
        $this->controlla(Status::warning());

        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 0, ['file' => $this->archivio(0)]);
        $this->controlla(Status::ok());
    }

    public function test_un_backup_interrotto_conta_come_fallito(): void
    {
        $this->archivio(20);
        $riga = EsecuzioneBackup::query()->create(['stato' => EsecuzioneBackup::IN_CORSO, 'iniziato_il' => now()->subHours(5)]);
        $this->controlla(Status::ok());

        $riga->update(['iniziato_il' => now()->subHours(7)]);
        $this->controlla(Status::warning());
    }

    public function test_un_backup_a_mano_interrotto_non_conta_dopo_quello_della_notte(): void
    {
        $riga = EsecuzioneBackup::query()->create(['stato' => EsecuzioneBackup::IN_CORSO, 'iniziato_il' => now()->subHours(7)]);
        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 2, ['file' => $this->archivio(2), 'iniziato_il' => now()->subHours(3)]);

        $this->controlla(Status::ok());
        $this->assertSame(EsecuzioneBackup::FALLITO, $riga->refresh()->stato);
        // Uno iniziato dopo invece conta
        $this->esecuzione(EsecuzioneBackup::FALLITO, 0, ['iniziato_il' => now()->subHour()]);
        $this->controlla(Status::warning());
    }

    public function test_la_copia_del_solo_database_non_nasconde_quella_completa_fallita(): void
    {
        SpazioBackup::query()->create(['tipo' => SpazioBackup::SFTP, 'dati' => ['host' => 'sftp.example.com'], 'copie' => 2, 'attivo' => true]);
        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 3, ['file' => $this->archivio(3), 'copia_stato' => EsecuzioneBackup::FALLITO]);
        $this->travel(1)->minutes();
        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 0, ['file' => $this->archivio(0, '-solo-database'), 'copia_stato' => EsecuzioneBackup::RIUSCITO]);

        $this->assertStringContainsString('fuori dal server', $this->controlla(Status::warning())->getNotificationMessage());
    }

    public function test_copia_esterna_fallita_solo_se_accesa(): void
    {
        $spazio = SpazioBackup::query()->create(['tipo' => SpazioBackup::SFTP, 'dati' => ['host' => 'sftp.example.com'], 'copie' => 2, 'attivo' => true]);
        $this->esecuzione(EsecuzioneBackup::RIUSCITO, 3, ['file' => $this->archivio(3), 'copia_stato' => EsecuzioneBackup::FALLITO, 'copia_errore' => 'sftp.example.com non risponde']);

        $messaggio = $this->controlla(Status::warning())->getNotificationMessage();
        $this->assertStringContainsString('fuori dal server', $messaggio);
        $this->assertStringNotContainsString('sftp.example.com', $messaggio);

        $spazio->update(['attivo' => false]);
        $this->controlla(Status::ok());
    }

    public function test_la_risposta_json_contiene_il_backup(): void
    {
        config(['health.secret_token' => 'token-di-prova']);
        $this->esecuzione(EsecuzioneBackup::FALLITO, 1, ['errore' => 'dettaglio interno']);
        $this->archivio(1);
        Health::clearChecks()->checks([BackupCheck::new()->label('Backup')]);

        $risposta = $this->get('/health/json', ['X-Secret-Token' => 'token-di-prova'])->assertOk();

        $risposta->assertJsonPath('checkResults.0.status', 'warning')->assertDontSee('dettaglio interno');
    }
}
