<?php

namespace App\Services\Tessere;

use RuntimeException;

/**
 * Il socio ha già una tessera non annullata per l'anno richiesto (vincolo
 * unique socio + anno_non_annullata, issue #21). Anche una tessera con stato
 * 'Scaduta' memorizzato (valore legacy) conta: è una tessera reale di
 * quell'anno e va annullata prima di emetterne un'altra. Il messaggio è in
 * italiano e pensato per essere mostrato all'utente come errore di
 * validazione.
 */
class TesseraGiaPresenteException extends RuntimeException
{
    /**
     * L'anno richiesto serve solo a comporre il messaggio.
     */
    public function __construct(int $anno, ?AnnoSociale $annoSociale = null)
    {
        $anno = $annoSociale?->scritto($anno) ?? $anno;
        parent::__construct("Il socio ha già una tessera non annullata per l'anno {$anno} (anche se scaduta: va annullata prima di emetterne un'altra).");
    }
}
