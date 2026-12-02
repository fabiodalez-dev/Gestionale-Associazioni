<?php

namespace App\Console\Commands;

use App\Services\Email\DefaultEmailTemplates;
use Illuminate\Console\Command;

/**
 * Porta al predefinito attuale i template email mai personalizzati, in tutte
 * le associazioni; quelli personalizzati restano com'erano. Idempotente:
 * eseguito anche dall'aggiornamento in-app dopo le migration.
 */
class SincronizzaTemplateEmail extends Command
{
    protected $signature = 'app:sincronizza-template-email';

    protected $description = 'Aggiorna ai nuovi predefiniti i template email non personalizzati';

    public function handle(): int
    {
        $esito = DefaultEmailTemplates::sincronizza();

        $this->info(sprintf(
            'Template email: %d aggiornati al nuovo predefinito, %d personalizzati lasciati com\'erano.',
            $esito['aggiornati'],
            $esito['saltati'],
        ));

        return self::SUCCESS;
    }
}
