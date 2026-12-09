<?php

namespace App\Services\Asd;

use App\Models\DocumentoSocio;
use App\Models\Socio;

/**
 * Riga dell'elenco dei certificati medici (CertificatiMedici::elenco()):
 * il socio, il suo certificato corrente (null se manca) e lo stato.
 */
final class CertificatoSocio
{
    public function __construct(
        public readonly Socio $socio,
        public readonly ?DocumentoSocio $documento,
        public readonly string $stato,
    ) {}
}
