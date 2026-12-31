<?php

namespace App\Contracts;

/**
 * Modello che porta le sue scadenze nello scadenzario unificato. La query usa
 * gli scope del modello: tenant e sede restano applicati.
 */
interface HaScadenze
{
    /**
     * Scadenze ancora da fare tra due giorni, estremi inclusi.
     *
     * @api chiamato da Scadenzario sulle classi di FONTI
     *
     * @return list<array{titolo: string, dettaglio: string, data: \DateTimeInterface|null, url: string, importo?: float}>
     */
    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array;
}
