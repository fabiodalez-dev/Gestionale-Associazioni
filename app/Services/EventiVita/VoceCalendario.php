<?php

namespace App\Services\EventiVita;

use DateTimeInterface;

/**
 * Voce neutra di un calendario iCalendar (VEVENT), indipendente dal modello
 * di origine: eventi, turni, riunioni, scadenze… (issue #38).
 *
 * $inizio e $fine sono l'ora italiana scritta a mano, senza fuso;
 * $aggiornatoIl è un istante UTC.
 *
 * Con $giornaliero = true l'evento è "tutto il giorno": DTSTART/DTEND
 * diventano VALUE=DATE e $fine, se assente, vale il giorno stesso.
 */
final readonly class VoceCalendario
{
    public function __construct(
        public string $uid,
        public DateTimeInterface $inizio,
        public string $titolo,
        public ?DateTimeInterface $fine = null,
        public bool $giornaliero = false,
        public ?string $luogo = null,
        public ?string $url = null,
        public ?string $descrizione = null,
        public ?DateTimeInterface $aggiornatoIl = null,
        // SEQUENCE: chi ha già la voce la sostituisce solo se il numero cresce
        public int $revisione = 0,
        public bool $annullata = false,
        /** «latitudine;longitudine» */
        public ?string $geo = null,
    ) {}
}
