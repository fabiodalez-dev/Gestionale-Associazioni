<?php

namespace Tests\Feature\Piattaforma;

use App\Console\Commands\LogPulisci;
use App\Models\Accesso;
use App\Models\Associazione;
use App\Models\EmailLog;
use App\Models\Importazione;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #70 — Conservazione di log email, accessi falliti e file temporanei:
 * per ogni categoria una riga appena dentro e una appena oltre il limite.
 */
class LogPulisciTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 6, 15)->setTime(3, 45));
        $this->associazione = Associazione::factory()->create();
    }

    private function emailLog(?string $quando, string $status = EmailLog::STATUS_SENT, ?Associazione $associazione = null): string
    {
        $id = (string) Str::uuid();
        DB::table('email_log')->insert([
            'id' => $id, 'associazione_id' => ($associazione ?? $this->associazione)->id,
            'to_email' => 'socio@example.com', 'subject' => 'Oggetto', 'status' => $status, 'sent_at' => $quando,
        ]);

        return $id;
    }

    private function accesso(string $esito, string $quando): string
    {
        $id = (string) Str::uuid();
        DB::table('accessi')->insert([
            'id' => $id, 'associazione_id' => $this->associazione->id, 'guard' => 'web',
            'email_tentata' => 'x@example.com', 'esito' => $esito, 'created_at' => $quando, 'updated_at' => $quando,
        ]);

        return $id;
    }

    public function test_email_log_oltre_12_mesi_diventa_conteggio_mensile(): void
    {
        $dentro = $this->emailLog('2025-06-15 03:46:00');
        $oltre = $this->emailLog('2025-06-15 03:44:00');
        $this->emailLog('2025-06-01 10:00:00', EmailLog::STATUS_FAILED);
        $this->emailLog('2025-06-02 10:00:00', EmailLog::STATUS_FAILED);
        $this->emailLog('2025-05-31 23:00:00');
        $altra = Associazione::factory()->create();
        $this->emailLog('2025-01-10 09:00:00', EmailLog::STATUS_SENT, $altra);

        $this->artisan('log:pulisci')->expectsOutputToContain('email_log: 5 righe')->assertSuccessful();

        $this->assertDatabaseHas('email_log', ['id' => $dentro]);
        $this->assertDatabaseMissing('email_log', ['id' => $oltre]);
        $this->assertSame(1, DB::table('email_log')->count());

        $conteggi = DB::table('email_log_conteggi')->orderBy('associazione_id')->orderBy('mese')->orderBy('status')
            ->get(['associazione_id', 'mese', 'status', 'totale'])
            ->map(fn ($r) => [$r->associazione_id === $altra->id ? 'altra' : 'questa', $r->mese, $r->status, (int) $r->totale])
            ->sortBy(fn ($r) => implode('|', $r))->values()->all();
        $this->assertSame([
            ['altra', '2025-01', 'sent', 1],
            ['questa', '2025-05', 'sent', 1],
            ['questa', '2025-06', 'failed', 2],
            ['questa', '2025-06', 'sent', 1],
        ], $conteggi);

        // Un secondo passaggio somma ai conteggi esistenti, senza duplicarli
        $this->emailLog('2025-06-03 10:00:00', EmailLog::STATUS_FAILED);
        $this->artisan('log:pulisci')->assertSuccessful();
        $this->assertSame(3, (int) DB::table('email_log_conteggi')->where(['associazione_id' => $this->associazione->id, 'mese' => '2025-06', 'status' => 'failed'])->value('totale'));
        $this->assertSame(4, DB::table('email_log_conteggi')->count());
    }

    public function test_email_log_senza_data_di_invio_non_resta_per_sempre(): void
    {
        // sent_at è nullable: una riga senza data (dati importati o ripristinati)
        // non è mai "oltre 12 mesi" e resterebbe per sempre
        $senzaData = $this->emailLog(null, EmailLog::STATUS_FAILED);

        $this->artisan('log:pulisci')->assertSuccessful();
        // Non si cancella subito: la conservazione parte da quando la pulizia la trova
        $this->assertDatabaseHas('email_log', ['id' => $senzaData, 'sent_at' => now()->toDateTimeString()]);

        $this->travel(LogPulisci::MESI_EMAIL_LOG)->months();
        $this->travel(1)->minutes();
        $this->artisan('log:pulisci')->expectsOutputToContain('email_log: 1 righe')->assertSuccessful();

        $this->assertDatabaseMissing('email_log', ['id' => $senzaData]);
        $this->assertSame(1, (int) DB::table('email_log_conteggi')->where(['associazione_id' => $this->associazione->id, 'mese' => '2026-06', 'status' => 'failed'])->value('totale'));
    }

    public function test_le_fallite_totali_in_impostazioni_email_contano_anche_gli_aggregati(): void
    {
        $admin = Utente::factory()->superAdmin()->create();
        $this->emailLog('2026-06-01 10:00:00', EmailLog::STATUS_FAILED);
        $this->emailLog('2024-03-01 10:00:00', EmailLog::STATUS_FAILED);
        $this->emailLog('2024-03-02 10:00:00', EmailLog::STATUS_FAILED);
        $this->artisan('log:pulisci')->assertSuccessful();
        $this->assertSame(1, DB::table('email_log')->count());

        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('email-impostazioni.index'))
            ->assertOk()
            ->assertViewHas('stats', fn (array $stats) => $stats['fallite_totali'] === 3);
    }

    public function test_accessi_falliti_oltre_90_giorni_login_e_logout_oltre_12_mesi(): void
    {
        $dentro = $this->accesso(Accesso::ESITO_FALLITO, '2026-03-17 03:46:00');
        $oltre = $this->accesso(Accesso::ESITO_FALLITO, '2026-03-17 03:44:00');
        $login = $this->accesso(Accesso::ESITO_LOGIN, '2025-06-15 03:46:00');
        $logout = $this->accesso(Accesso::ESITO_LOGOUT, '2025-06-15 03:46:00');
        $vecchi = [$this->accesso(Accesso::ESITO_LOGIN, '2025-06-15 03:44:00'), $this->accesso(Accesso::ESITO_LOGOUT, '2024-01-01 11:00:00')];

        $this->artisan('log:pulisci')->expectsOutputToContain('accessi: 1 tentativi')->expectsOutputToContain('accessi: 2 entrate e uscite')->assertSuccessful();
        foreach ($vecchi as $id) {
            $this->assertDatabaseMissing('accessi', ['id' => $id]);
        }

        $this->assertDatabaseHas('accessi', ['id' => $dentro]);
        $this->assertDatabaseMissing('accessi', ['id' => $oltre]);
        $this->assertDatabaseHas('accessi', ['id' => $login]);
        $this->assertDatabaseHas('accessi', ['id' => $logout]);
    }

    public function test_file_temporanei_oltre_7_giorni(): void
    {
        Storage::fake('local');
        $disco = Storage::disk('local');
        $disco->put(LogPulisci::CARTELLA_IMPORT.'/dentro.xlsx', 'x');
        $disco->put(LogPulisci::CARTELLA_IMPORT.'/oltre.xlsx', 'x');
        $disco->put('altro/vecchio.xlsx', 'x');
        touch($disco->path(LogPulisci::CARTELLA_IMPORT.'/dentro.xlsx'), now()->subDays(7)->addMinute()->getTimestamp());
        touch($disco->path(LogPulisci::CARTELLA_IMPORT.'/oltre.xlsx'), now()->subDays(7)->subMinute()->getTimestamp());
        touch($disco->path('altro/vecchio.xlsx'), now()->subYear()->getTimestamp());

        $excel = sys_get_temp_dir().'/logpulisci_excel_'.uniqid();
        File::ensureDirectoryExists($excel);
        config(['excel.temporary_files.local_path' => $excel]);
        file_put_contents("{$excel}/laravel-excel-vecchio.xlsx", 'x');
        file_put_contents("{$excel}/laravel-excel-recente.xlsx", 'x');
        touch("{$excel}/laravel-excel-vecchio.xlsx", now()->subDays(8)->getTimestamp());

        try {
            $this->artisan('log:pulisci')->expectsOutputToContain('file temporanei: 2 file')->assertSuccessful();

            $disco->assertExists(LogPulisci::CARTELLA_IMPORT.'/dentro.xlsx');
            $disco->assertMissing(LogPulisci::CARTELLA_IMPORT.'/oltre.xlsx');
            $disco->assertExists('altro/vecchio.xlsx');
            $this->assertFileDoesNotExist("{$excel}/laravel-excel-vecchio.xlsx");
            $this->assertFileExists("{$excel}/laravel-excel-recente.xlsx");
        } finally {
            File::deleteDirectory($excel);
        }
    }

    /**
     * File dell'import soci caricati e mai confermati: cancellati dopo 7
     * giorni come gli altri temporanei, tranne quello di un'importazione a
     * blocchi ancora in corso, che serve ai passi successivi.
     */
    public function test_file_dell_import_soci_oltre_7_giorni_tranne_quelli_in_corso(): void
    {
        Storage::fake('local');
        $disco = Storage::disk('local');
        $cartella = LogPulisci::CARTELLA_IMPORT_SOCI;
        foreach (['dentro', 'oltre', 'in-corso', 'completata'] as $nome) {
            $disco->put("{$cartella}/{$nome}.csv", 'cognome;nome');
        }
        touch($disco->path("{$cartella}/dentro.csv"), now()->subDays(7)->addMinute()->getTimestamp());
        foreach (['oltre', 'in-corso', 'completata'] as $nome) {
            touch($disco->path("{$cartella}/{$nome}.csv"), now()->subDays(7)->subMinute()->getTimestamp());
        }

        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        foreach ([Importazione::STATO_IN_CORSO => 'in-corso', Importazione::STATO_COMPLETATA => 'completata'] as $stato => $nome) {
            Importazione::withoutGlobalScopes()->forceCreate([
                'associazione_id' => $this->associazione->id,
                'utente_id' => $utente->id,
                'tipo' => Importazione::TIPO_SOCI,
                'nome_file' => "{$nome}.csv",
                'stato' => $stato,
                'percorso_file' => "{$cartella}/{$nome}.csv",
            ]);
        }

        $this->artisan('log:pulisci')->expectsOutputToContain('file temporanei: 2 file')->assertSuccessful();

        $disco->assertExists("{$cartella}/dentro.csv");
        $disco->assertExists("{$cartella}/in-corso.csv");
        $disco->assertMissing("{$cartella}/oltre.csv");
        $disco->assertMissing("{$cartella}/completata.csv");
    }

    public function test_activity_log_resta_intatto(): void
    {
        activity()->log('Operazione vecchia');
        DB::table('activity_log')->update(['created_at' => '2020-01-01 00:00:00']);
        $prima = DB::table('activity_log')->count();
        $this->assertGreaterThan(0, $prima);

        $this->artisan('log:pulisci')->assertSuccessful();

        $this->assertSame($prima, DB::table('activity_log')->count());
    }

    public function test_pianificato_ogni_notte_e_durate_nell_informativa(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('log:pulisci')->assertSuccessful();

        $informativa = view('privacy.informativa-predefinita', [
            'associazione' => $this->associazione,
        ])->render();
        foreach (['dodici mesi', 'gli accessi e le uscite, con indirizzo IP e browser, per dodici mesi', 'novanta giorni', 'sette giorni'] as $durata) {
            $this->assertStringContainsString($durata, $informativa);
        }
    }
}
