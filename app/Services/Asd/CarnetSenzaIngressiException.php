<?php

namespace App\Services\Asd;

use RuntimeException;

/**
 * Check-in a una lezione rifiutato: il socio non ha ingressi né un
 * abbonamento a periodo e l'associazione ha scelto il blocco (modalità
 * ASD/SSD, issue #83). Lanciata dentro la transazione del check-in perché
 * la partecipazione appena scritta venga annullata.
 */
class CarnetSenzaIngressiException extends RuntimeException
{
    public const CODICE = 'carnet_senza_ingressi';

    public function __construct()
    {
        parent::__construct('Nessun ingresso disponibile: il socio non ha un carnet valido né un abbonamento al corso. Check-in non consentito.');
    }
}
