<?php

namespace App\Support;

use App\Models\Utente;
use Closure;

/**
 * Esegue un lavoro chiesto dall'API come se partisse dalle pagine di
 * un'associazione: i filtri dei modelli (associazione e sedi) e le policy
 * leggono la sessione e l'utente, che le rotte dell'API non hanno. Senza, le
 * query senza filtro vedrebbero i dati di tutte le associazioni.
 */
final class NellAssociazione
{
    /**
     * @template T
     *
     * @param  Utente|null  $utente  chi possiede il token; null con una chiave API
     * @param  Closure(): T  $lavoro
     * @return T
     */
    public static function esegui(string $associazioneId, ?Utente $utente, Closure $lavoro): mixed
    {
        $guardia = auth()->guard('web');
        $utentePrima = $guardia->user();
        $associazionePrima = session('associazione_id');
        $utente === null ? $guardia->forgetUser() : $guardia->setUser($utente);
        session()->put('associazione_id', $associazioneId);
        try {
            return $lavoro();
        } finally {
            session()->put('associazione_id', $associazionePrima);
            $utentePrima === null ? $guardia->forgetUser() : $guardia->setUser($utentePrima);
        }
    }
}
