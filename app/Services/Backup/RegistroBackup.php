<?php

namespace App\Services\Backup;

use App\Models\EsecuzioneBackup;
use App\Models\SpazioBackup;
use App\Models\Utente;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Notifications\EventHandler;
use Throwable;

/**
 * Tiene nota di com'è andato ogni backup, pianificato o chiesto a mano, ed
 * esegue quelli chiesti dalla pagina. Singleton: l'esito arriva da un evento
 * mentre il comando è in corso, e va scritto sulla riga di quella richiesta.
 */
class RegistroBackup
{
    /** Codice di uscita di backup:run --isolated quando un altro backup è in corso. */
    public const OCCUPATO = 75;

    /** Oltre queste ore un backup «in corso» si considera interrotto. */
    private const ORE_MASSIME = 6;

    private ?EsecuzioneBackup $richiesta = null;

    private ?EsecuzioneBackup $salvato = null;

    public function __construct(private readonly ArchiviBackup $archivi) {}

    /** Mette in coda un backup. Falso se ce n'è già uno in attesa o in corso. */
    public function richiedi(Utente $utente): bool
    {
        // Il lucchetto sulla riga di chi chiede non basta: due super admin possono chiedere insieme
        return DB::transaction(function () use ($utente): bool {
            Utente::query()->where('ruolo', Utente::RUOLO_SUPER_ADMIN)->orderBy('id')->lockForUpdate()->get(['id']);
            $this->chiudiInterrotti();
            if (EsecuzioneBackup::query()->inAttesa()->exists()) {
                return false;
            }
            EsecuzioneBackup::query()->create(['stato' => EsecuzioneBackup::IN_CODA, 'utente_id' => $utente->id]);

            return true;
        });
    }

    /**
     * Un backup «in corso» da troppo tempo non finirà più: il server l'ha
     * fermato, o la riga viene dal database appena ripristinato.
     */
    public function chiudiInterrotti(): void
    {
        EsecuzioneBackup::query()->where('stato', EsecuzioneBackup::IN_CORSO)->where('iniziato_il', '<', now()->subHours(self::ORE_MASSIME))
            ->update(['stato' => EsecuzioneBackup::FALLITO, 'finito_il' => now(), 'errore' => 'Interrotto: il server ha fermato il lavoro a metà.']);
    }

    /** Dal cron: esegue il backup chiesto dalla pagina, se c'è. */
    public function eseguiRichiesto(): void
    {
        $riga = EsecuzioneBackup::query()->where('stato', EsecuzioneBackup::IN_CODA)->oldest()->first();
        if ($riga === null) {
            return;
        }
        $riga->update(['stato' => EsecuzioneBackup::IN_CORSO, 'iniziato_il' => now()]);
        $this->richiesta = $riga;
        $this->salvato = null;
        try {
            // L'esito si legge nella pagina: niente email
            $codice = Artisan::call('backup:run', ['--isolated' => self::OCCUPATO, '--disable-notifications' => true]);
            if ($codice === self::OCCUPATO) {
                // Sta girando quello pianificato: si riprova al prossimo minuto
                $riga->update(['stato' => EsecuzioneBackup::IN_CODA, 'iniziato_il' => null]);
            } elseif ($riga->stato === EsecuzioneBackup::IN_CORSO) {
                $this->chiudi($riga, 'Backup non riuscito: il comando è uscito con il codice '.$codice.'.');
            }
        } catch (Throwable $e) {
            report($e);
            $this->chiudi($riga, $e->getMessage());
        } finally {
            $this->richiesta = null;
            // L'opzione le spegne per tutto il processo, non solo per questo backup
            EventHandler::enable();
        }
    }

    public function riuscito(BackupWasSuccessful $evento): void
    {
        // Un errore nel registro non deve far risultare fallito un backup riuscito
        rescue(function (): void {
            $this->salvato = $this->riga();
            if (SpazioBackup::query()->where('attivo', true)->exists()) {
                $this->salvato->copia_stato = EsecuzioneBackup::IN_CODA;
            }
            $this->salvato->fill(['stato' => EsecuzioneBackup::RIUSCITO, 'file' => $this->archivi->elenco()[0]['nome'] ?? null, 'finito_il' => now()])->save();
        });
    }

    public function fallito(BackupHasFailed $evento): void
    {
        rescue(function () use ($evento): void {
            // L'archivio c'è: è andato storto qualcosa dopo
            if ($this->salvato !== null) {
                $this->emailNonPartita($evento->exception);

                return;
            }
            $this->chiudi($this->riga(), $evento->exception->getMessage());
        });
    }

    /** L'archivio è salvato, ma l'email che lo annuncia no: si legge nella pagina. */
    public function emailNonPartita(Throwable $errore): void
    {
        rescue(fn () => $this->salvato?->update(['errore' => Str::limit('Archivio salvato, ma l\'avviso per email non è partito: '.$errore->getMessage(), 490)]));
    }

    private function riga(): EsecuzioneBackup
    {
        return $this->richiesta ?? new EsecuzioneBackup;
    }

    private function chiudi(EsecuzioneBackup $riga, string $errore): void
    {
        $riga->fill(['stato' => EsecuzioneBackup::FALLITO, 'finito_il' => now(), 'errore' => Str::limit($errore, 490)])->save();
    }
}
