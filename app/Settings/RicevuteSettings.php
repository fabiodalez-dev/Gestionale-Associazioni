<?php

namespace App\Settings;

/**
 * Impostazioni delle ricevute (#113, parte della #83): dicitura per la
 * detrazione delle spese sportive dei ragazzi da 5 a 18 anni (art. 15,
 * comma 1, lettera i-quinquies del TUIR). Spenta di default.
 */
class RicevuteSettings extends ImpostazioniAssociazione
{
    /**
     * Testo predefinito: contiene i dati che il DM 28/03/2007 chiede sulla
     * ricevuta oltre a quelli già stampati (ente, importo, data).
     */
    public const TESTO_DETRAZIONE_DEFAULT = "Ai fini della detrazione prevista dall'art. 15, comma 1, lettera i-quinquies, del TUIR (DPR 917/1986) e dal DM 28 marzo 2007, si attesta che la somma di € {importo} è stata versata per l'iscrizione annuale e l'abbonamento all'attività sportiva dilettantistica di {praticante}, nato/a il {data_nascita}, codice fiscale {codice_fiscale_praticante}. Attività sportiva praticata: {attivita}. Il pagamento, relativo all'anno {anno}, è stato effettuato da {pagante}, codice fiscale {codice_fiscale_pagante}.";

    /** Attività stampata quando il socio non ha un tesseramento sportivo nella stagione. */
    public const ATTIVITA_DEFAULT = 'attività sportiva dilettantistica';

    /**
     * Segnaposto del testo e loro descrizione (mostrata nelle configurazioni).
     *
     * @api usato nella vista delle configurazioni
     */
    public const SEGNAPOSTO = [
        '{praticante}' => 'nome e cognome del ragazzo',
        '{data_nascita}' => 'data di nascita del ragazzo',
        '{codice_fiscale_praticante}' => 'codice fiscale del ragazzo',
        '{pagante}' => 'nome di chi paga (genitore o tutore)',
        '{codice_fiscale_pagante}' => 'codice fiscale di chi paga',
        '{attivita}' => 'attività sportiva praticata',
        '{anno}' => 'anno del pagamento',
        '{importo}' => 'importo versato',
    ];

    /** Se vero, le ricevute delle quote dei soci tra 5 e 18 anni riportano la dicitura. */
    public bool $detrazione_sport;

    /** Testo della dicitura, con i segnaposto di SEGNAPOSTO. */
    public string $detrazione_sport_testo;

    /** Attività sportiva di ripiego, senza un tesseramento sportivo nella stagione. */
    public string $detrazione_sport_attivita;

    public static function group(): string
    {
        return 'ricevute';
    }

    /** Nessuna colonna corrispondente su `associazioni`. */
    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $testo = trim((string) ($valori['detrazione_sport_testo'] ?? ''));
        $attivita = trim((string) ($valori['detrazione_sport_attivita'] ?? ''));

        return [
            'detrazione_sport' => filter_var($valori['detrazione_sport'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'detrazione_sport_testo' => $testo !== '' ? $testo : self::TESTO_DETRAZIONE_DEFAULT,
            'detrazione_sport_attivita' => $attivita !== '' ? $attivita : self::ATTIVITA_DEFAULT,
        ];
    }
}
