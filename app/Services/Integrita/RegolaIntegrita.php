<?php

namespace App\Services\Integrita;

use Illuminate\Database\Query\Builder;

/**
 * Regola di integrità dei dati (issue #67): la stessa query serve per
 * rilevare le anomalie e, se la regola è riparabile, per ripararle. Le query
 * lavorano sulle tabelle (niente scope di tenant): il filtro
 * sull'associazione è esplicito, null = tutte (console).
 */
interface RegolaIntegrita
{
    public function codice(): string;

    public function titolo(): string;

    /** Righe anomale; ogni riga ha almeno id e associazione_id. */
    public function query(?string $associazioneId): Builder;

    /** Descrizione leggibile di una riga della query, per gli esempi. */
    public function descrivi(object $riga): string;

    public function riparabile(): bool;

    /** Ripara le anomalie dell'associazione e restituisce quante ne ha sistemate. */
    public function ripara(string $associazioneId): int;

    /** Cosa fare a mano quando la regola non è riparabile in automatico. */
    public function istruzioniManuali(): string;
}
