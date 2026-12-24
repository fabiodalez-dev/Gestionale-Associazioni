<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Models\IscrizioneCorso;
use App\Services\Asd\CorsiService;
use Illuminate\Console\Command;

/**
 * Iscrizioni online con la prima quota non pagata in tempo: il posto torna
 * libero e passa al primo in lista d'attesa.
 */
class CorsiLiberaPosti extends Command
{
    protected $signature = 'corsi:libera-posti';

    protected $description = 'Libera i posti dei corsi non pagati entro la scadenza';

    public function handle(CorsiService $corsi): int
    {
        $liberati = 0;
        IscrizioneCorso::query()->withoutGlobalScopes()->where('stato', IscrizioneCorso::STATO_ATTIVA)->where('paga_entro', '<', now())
            // Con i corsi spenti nessuno perde il posto né viene addebitato
            ->whereIn('associazione_id', Associazione::query()->get()->filter(fn (Associazione $a): bool => $a->corsi() !== null)->modelKeys())
            ->orderBy('paga_entro')->limit(500)->get()
            ->each(function (IscrizioneCorso $iscrizione) use ($corsi, &$liberati): void {
                try {
                    $liberati += $corsi->liberaNonPagata($iscrizione) ? 1 : 0;
                } catch (\Throwable $e) {
                    // Una non riuscita non ferma le altre: si riprova al prossimo giro
                    report($e);
                }
            });
        $this->info("Posti liberati: {$liberati}");

        return self::SUCCESS;
    }
}
