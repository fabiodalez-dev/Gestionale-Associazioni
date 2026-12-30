<?php

namespace App\Console\Commands;

use App\Models\Accesso;
use App\Models\Importazione;
use App\Services\Accesso\SessioniStaff;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Conservazione dei log e dei file temporanei (#70), sul modello di
 * cestino:svuota: durate fisse (riportate nella sezione Conservazione
 * dell'informativa predefinita), una riga di output per categoria, su tutti
 * i tenant e a blocchi per non tenere bloccate tabelle grandi.
 *
 * - email_log: righe oltre 12 mesi, dopo averne sommato i totali per mese ed
 *   esito in email_log_conteggi (quelle senza sent_at contano da quando la
 *   pulizia le trova);
 * - accessi: tentativi falliti oltre 90 giorni, login e logout oltre 12 mesi;
 * - dispositivi dello staff (sessioni_staff) non usati da oltre 12 mesi;
 * - log di sicurezza (se acceso): dopo 7 giorni il file si mette da parte e
 *   dopo altri 7 si cancella;
 * - file temporanei oltre 7 giorni: import di anagrafica-pro rimasti in
 *   anteprima senza essere applicati, file dell'import soci caricati e mai
 *   confermati (tranne quelli delle importazioni a blocchi ancora in corso)
 *   e residui di Laravel Excel.
 *
 * I job falliti (7 giorni, queue:prune-failed) e l'audit activity_log (365
 * giorni o la durata scelta dall'associazione, activitylog:clean) hanno già la loro pulizia in routes/console.php.
 */
class LogPulisci extends Command
{
    public const MESI_EMAIL_LOG = 12;

    public const GIORNI_ACCESSI_FALLITI = 90;

    public const MESI_ACCESSI = 12;

    public const GIORNI_FILE_TEMPORANEI = 7;

    private const GIORNI_LOG_SICUREZZA = 7;

    /** Usata da queue:prune-failed in routes/console.php. */
    public const ORE_JOB_FALLITI = 168;

    public const CARTELLA_IMPORT = 'anagrafica-pro/import-aggiornamenti';

    /** File parcheggiati dall'import soci (ImportSociController::CARTELLA). */
    public const CARTELLA_IMPORT_SOCI = 'soci/import';

    private const BLOCCO = 1000;

    protected $signature = 'log:pulisci';

    protected $description = 'Cancella log email, accessi e file temporanei oltre i tempi di conservazione';

    public function handle(): int
    {
        $this->info('email_log: '.$this->pulisciEmailLog().' righe archiviate nei conteggi mensili e cancellate (oltre '.self::MESI_EMAIL_LOG.' mesi)');
        $this->info('accessi: '.$this->pulisciAccessi([Accesso::ESITO_FALLITO], now()->subDays(self::GIORNI_ACCESSI_FALLITI)).' tentativi falliti cancellati (oltre '.self::GIORNI_ACCESSI_FALLITI.' giorni)');
        $this->info('accessi: '.$this->pulisciAccessi([Accesso::ESITO_LOGIN, Accesso::ESITO_LOGOUT], now()->subMonths(self::MESI_ACCESSI)).' entrate e uscite cancellate (oltre '.self::MESI_ACCESSI.' mesi)');
        $this->info('sessioni_staff: '.DB::table('sessioni_staff')->where('ultimo_uso_at', '<', now()->subMonths(SessioniStaff::MESI))->delete().' accessi da dispositivi cancellati (oltre '.SessioniStaff::MESI.' mesi)');
        $this->info('log di sicurezza: '.($this->giraLogSicurezza() ? 'file messo da parte' : 'niente da fare'));
        $this->info('file temporanei: '.$this->pulisciFileTemporanei().' file cancellati (oltre '.self::GIORNI_FILE_TEMPORANEI.' giorni)');

        return self::SUCCESS;
    }

    /** Contiene indirizzi IP: non deve crescere per sempre dove manca logrotate. Fail2ban passa da solo al file nuovo. */
    private function giraLogSicurezza(): bool
    {
        $file = (string) config('logging.channels.sicurezza.path');
        $vecchio = $file.'.1';
        $limite = now()->subDays(self::GIORNI_LOG_SICUREZZA);
        if (is_file($vecchio) && filemtime($vecchio) < $limite->getTimestamp()) {
            File::delete($vecchio);
        }
        // La data della prima riga dice da quanto tempo si scrive in questo file
        $inizio = is_file($file) ? (string) @file_get_contents($file, length: 40) : '';
        if (preg_match('/^\[(\d{4}-\d{2}-\d{2}T[\d:]{8}[+-]\d{2}:\d{2})\]/', $inizio, $data) !== 1 || Carbon::parse($data[1])->gt($limite)) {
            return false;
        }

        return @rename($file, $vecchio);
    }

    /**
     * Per ogni blocco, nella stessa transazione: totali sommati in
     * email_log_conteggi e righe cancellate. Un'interruzione a metà non
     * conta mai due volte né perde righe.
     */
    private function pulisciEmailLog(): int
    {
        // sent_at è nullable: una riga senza data (importata o ripristinata)
        // non risulterebbe mai oltre il limite e resterebbe per sempre. La
        // conservazione parte da quando la pulizia la trova: niente
        // cancellazione immediata di dati di cui non si conosce l'età
        DB::table('email_log')->whereNull('sent_at')->update(['sent_at' => now()]);

        $limite = now()->subMonths(self::MESI_EMAIL_LOG);
        $totale = 0;

        do {
            $cancellate = DB::transaction(function () use ($limite): int {
                $righe = DB::table('email_log')
                    ->where('sent_at', '<', $limite)
                    ->orderBy('sent_at')
                    ->limit(self::BLOCCO)
                    ->lockForUpdate()
                    ->get(['id', 'associazione_id', 'status', 'sent_at']);

                if ($righe->isEmpty()) {
                    return 0;
                }

                $gruppi = $righe->countBy(fn (object $r) => $r->associazione_id.'|'.Carbon::parse($r->sent_at)->format('Y-m').'|'.$r->status);
                foreach ($gruppi as $chiave => $conteggio) {
                    [$associazioneId, $mese, $status] = explode('|', (string) $chiave, 3);
                    $this->sommaConteggio($associazioneId, $mese, $status, $conteggio);
                }

                DB::table('email_log')->whereIn('id', $righe->pluck('id'))->delete();

                return $righe->count();
            });
            $totale += $cancellate;
        } while ($cancellate === self::BLOCCO);

        return $totale;
    }

    private function sommaConteggio(string $associazioneId, string $mese, string $status, int $conteggio): void
    {
        $chiave = ['associazione_id' => $associazioneId, 'mese' => $mese, 'status' => $status];

        $esistente = DB::table('email_log_conteggi')->where($chiave)->lockForUpdate()->first(['id']);
        if ($esistente !== null) {
            DB::table('email_log_conteggi')->where('id', $esistente->id)->increment('totale', $conteggio);
        } else {
            DB::table('email_log_conteggi')->insert($chiave + ['totale' => $conteggio]);
        }
    }

    /** @param  list<string>  $esiti */
    private function pulisciAccessi(array $esiti, CarbonInterface $limite): int
    {
        $totale = 0;

        do {
            $id = DB::table('accessi')
                ->whereIn('esito', $esiti)
                ->where('created_at', '<', $limite)
                ->limit(self::BLOCCO)
                ->pluck('id');
            $cancellati = $id->isEmpty() ? 0 : DB::table('accessi')->whereIn('id', $id)->delete();
            $totale += $cancellati;
        } while ($id->count() === self::BLOCCO);

        return $totale;
    }

    private function pulisciFileTemporanei(): int
    {
        $limite = now()->subDays(self::GIORNI_FILE_TEMPORANEI)->getTimestamp();
        $cancellati = 0;

        // Il file di un import a blocchi (#57) ancora in corso serve ai passi
        // successivi: resta finché l'import finisce o viene chiuso come
        // abbandonato (importazioni:chiudi-abbandonate, che lo cancella)
        $inUso = Importazione::withoutGlobalScopes()
            ->where('stato', Importazione::STATO_IN_CORSO)
            ->whereNotNull('percorso_file')
            ->pluck('percorso_file')
            ->flip();

        $disco = Storage::disk('local');
        foreach ([self::CARTELLA_IMPORT, self::CARTELLA_IMPORT_SOCI] as $cartella) {
            foreach ($disco->files($cartella) as $file) {
                if (! $inUso->has($file) && $disco->lastModified($file) < $limite && $disco->delete($file)) {
                    $cancellati++;
                }
            }
        }

        // Laravel Excel lascia qui i file intermedi se un import o un export si interrompe
        $cartellaExcel = (string) config('excel.temporary_files.local_path', storage_path('framework/cache/laravel-excel'));
        if (File::isDirectory($cartellaExcel)) {
            foreach (File::files($cartellaExcel) as $file) {
                if ($file->getMTime() < $limite && File::delete($file->getPathname())) {
                    $cancellati++;
                }
            }
        }

        return $cancellati;
    }
}
