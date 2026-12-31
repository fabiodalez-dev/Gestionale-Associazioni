<?php

namespace App\Console\Commands;

use App\Models\Annuncio;
use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Console\Command;

/** Gli annunci programmati diventano visibili senza che nessuno li salvi: i programmi collegati lo sanno da qui. */
class AnnunciWebhook extends Command
{
    protected $signature = 'annunci:webhook';

    protected $description = 'Avvisa i webhook degli annunci programmati che sono appena diventati visibili';

    public function handle(WebhookInUscita $webhook): int
    {
        $avvisati = 0;
        foreach (Annuncio::allTenants()->pubblicati()->whereNull('webhook_inviato_at')->lazyById(100) as $annuncio) {
            $avvisati += (int) $webhook->annuncioVisibile($annuncio);
        }
        $this->info('Annunci diventati visibili: '.$avvisati);

        return self::SUCCESS;
    }
}
