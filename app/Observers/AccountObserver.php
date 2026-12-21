<?php

namespace App\Observers;

use App\Models\Account;
use App\Services\Economia\EstrattoContoService;

/**
 * Estratto conto del socio (issue #61): quando un account viene collegato a
 * un socio (o scollegato) le sue prenotazioni a pagamento passano
 * all'estratto conto del socio giusto.
 */
class AccountObserver
{
    public function __construct(private readonly EstrattoContoService $estrattoConto) {}

    public function saved(Account $account): void
    {
        if ($account->wasChanged('socio_id')) {
            $this->estrattoConto->sincronizzaPrenotazioniAccount((string) $account->getKey());
        }
    }
}
