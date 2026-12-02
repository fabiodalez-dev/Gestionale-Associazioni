<?php

namespace App\Services\Pagamenti;

use App\Models\Quota;
use RuntimeException;

/**
 * La quota risulta già pagata quando si prova a registrarne il pagamento
 * (issue #62): porta con sé la quota com'è sul database, per mostrare data,
 * metodo e ricevuta del pagamento esistente.
 */
class QuotaGiaPagataException extends RuntimeException
{
    public function __construct(public readonly Quota $quota)
    {
        parent::__construct('Questa quota risulta già pagata.');
    }
}
