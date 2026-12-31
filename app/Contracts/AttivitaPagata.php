<?php

namespace App\Contracts;

/**
 * Attività che nasce con una quota da pagare (#404): l'iscrizione a un corso,
 * uno spazio prenotato. Una nuova funzione a pagamento realizza questo
 * contratto e indica se stessa nella quota (riferimento_type e _id).
 */
interface AttivitaPagata
{
    /** La quota è stata pagata, nella stessa transazione. Può arrivare più volte. */
    public function quotaPagata(): void;

    /** Come si chiama per la segreteria, quando il pagamento torna indietro. Null se è già chiusa. */
    public function nomeAttivita(): ?string;
}
