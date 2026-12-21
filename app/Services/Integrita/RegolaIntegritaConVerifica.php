<?php

namespace App\Services\Integrita;

/**
 * Regola di integrità che SQL da solo non basta a decidere (per esempio un
 * file su disco): query() restituisce i candidati e verifica() dice quali
 * sono davvero anomali. IntegritaService conta ed elenca solo quelli.
 */
interface RegolaIntegritaConVerifica extends RegolaIntegrita
{
    /** Vero se la riga candidata è un'anomalia. */
    public function verifica(object $riga): bool;
}
