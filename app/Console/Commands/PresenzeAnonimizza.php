<?php

namespace App\Console\Commands;

use App\Services\PresenzeSede\AnonimizzaPresenzeService;
use Illuminate\Console\Command;

/**
 * Anonimizza le presenze in sede più vecchie di 365 giorni, su tutti i
 * tenant (issue #52). Pianificato ogni notte in routes/console.php.
 */
class PresenzeAnonimizza extends Command
{
    protected $signature = 'presenze:anonimizza';

    protected $description = 'Anonimizza le presenze in sede più vecchie di '.AnonimizzaPresenzeService::GIORNI_CONSERVAZIONE.' giorni';

    public function handle(AnonimizzaPresenzeService $servizio): int
    {
        $righe = $servizio->anonimizzaScadute();

        $this->info("Presenze anonimizzate: {$righe}");

        return self::SUCCESS;
    }
}
