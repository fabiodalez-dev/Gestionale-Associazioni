<?php

namespace App\Services\Asd;

use App\Models\DocumentoSocio;
use App\Models\Socio;

/**
 * Riga dell'elenco dei certificati medici (CertificatiMedici::elenco()):
 * il socio, il suo certificato corrente (null se manca) e lo stato. Nei
 * promemoria, senzaEmail segna i certificati per cui non è partita alcuna
 * email (opt-out del socio, nessun indirizzo, invio fallito).
 */
final class CertificatoSocio
{
    public function __construct(
        public readonly Socio $socio,
        public readonly ?DocumentoSocio $documento,
        public readonly string $stato,
        public readonly bool $senzaEmail = false,
    ) {}
}
