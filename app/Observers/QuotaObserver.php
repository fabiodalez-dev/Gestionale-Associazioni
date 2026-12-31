<?php

namespace App\Observers;

use App\Models\Quota;
use App\Services\Economia\EstrattoContoService;
use App\Services\Quote\AttivitaPagate;

/**
 * Estratto conto del socio (issue #61): ogni creazione, pagamento, cambio di
 * importo o di socio, annullo ed eliminazione di una quota si riflette in righe di
 * addebito, pagamento o storno. Le righe si scrivono nello stesso processo
 * della modifica: se la modifica è in una transazione, ne fanno parte.
 */
class QuotaObserver
{
    public function __construct(private readonly EstrattoContoService $estrattoConto) {}

    public function saved(Quota $quota): void
    {
        if ($quota->wasRecentlyCreated || $quota->wasChanged(['importo', 'socio_id', 'data_pagamento', 'annullata_at'])) {
            $this->estrattoConto->sincronizzaQuota($quota);
        }
        // Da qualunque parte arrivi l'incasso: sportello, online, SEPA, banca
        if ($quota->data_pagamento !== null && ($quota->wasRecentlyCreated || $quota->wasChanged('data_pagamento'))) {
            AttivitaPagate::pagata($quota);
        }
    }

    public function deleted(Quota $quota): void
    {
        $this->estrattoConto->sincronizzaQuota($quota, eliminata: true);
    }
}
