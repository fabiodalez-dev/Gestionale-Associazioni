<?php

namespace App\Settings;

/**
 * Dati per le attestazioni ai donatori e per la comunicazione delle
 * erogazioni liberali all'Agenzia delle entrate (730 precompilato).
 */
class DonazioniSettings extends ImpostazioniAssociazione
{
    /** Tipologia dell'ente nel tracciato dell'Agenzia (campo 11). */
    public const TIPOLOGIE = [
        '8' => 'Altro ente iscritto al RUNTS (APS, enti filantropici…)',
        '4' => 'Organizzazione di volontariato',
        '0' => 'Onlus',
        '6' => 'Fondazione o associazione riconosciuta per beni artistici, storici e paesaggistici',
        '7' => 'Fondazione o associazione riconosciuta per la ricerca scientifica',
    ];

    public string $tipologia;

    /** Requisiti dell'art. 14 comma 2 D.L. 35/2005, chiesti solo alle tipologie 6 e 7. */
    public bool $requisiti;

    /** Testo aggiunto all'attestazione, scritto con il consulente. */
    public string $testo_attestazione;

    /** Una ricevuta numerata per ogni donazione: la serie è quella delle quote, quindi si sceglie. */
    public bool $ricevute;

    public static function group(): string
    {
        return 'donazioni';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $tipologia = (string) ($valori['tipologia'] ?? '8');

        return [
            'tipologia' => isset(self::TIPOLOGIE[$tipologia]) ? $tipologia : '8',
            'requisiti' => (bool) ($valori['requisiti'] ?? false),
            'ricevute' => (bool) ($valori['ricevute'] ?? false),
            'testo_attestazione' => trim((string) ($valori['testo_attestazione'] ?? '')),
        ];
    }
}
