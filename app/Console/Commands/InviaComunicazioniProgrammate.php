<?php

namespace App\Console\Commands;

use App\Models\ComunicazioneProgrammata;
use App\Services\Email\InvioComunicazioni;
use Illuminate\Console\Command;
use Throwable;

/** Mette in coda le comunicazioni e le newsletter arrivate alla loro ora. */
class InviaComunicazioniProgrammate extends Command
{
    protected $signature = 'comunicazioni:invia-programmate';

    protected $description = 'Accoda le comunicazioni e le newsletter programmate la cui ora è passata';

    public function handle(InvioComunicazioni $invio): int
    {
        $errori = 0;
        $dovute = ComunicazioneProgrammata::allTenants()
            ->where('stato', ComunicazioneProgrammata::STATO_PROGRAMMATA)
            ->where('invia_dal', '<=', now())
            ->orderBy('invia_dal')
            ->get(['id', 'associazione_id']);

        foreach ($dovute as $programmata) {
            try {
                $esito = $invio->invia($programmata);
                $this->line("[{$programmata->id}] ".($esito->stato ?? 'già gestita').'.');
            } catch (Throwable $e) {
                // Resta programmata e si riprova al giro dopo; le altre partono lo stesso
                report($e);
                $errori++;
            }
        }

        return $errori === 0 ? self::SUCCESS : self::FAILURE;
    }
}
