<?php

namespace App\Settings;

/** Decadenza per morosità: spenta finché l'associazione non scrive le regole del suo statuto. */
class MorositaSettings extends ImpostazioniAssociazione
{
    public const TESTO = "Gentile {NOME} {COGNOME},\n\nnonostante i solleciti non risulta pagata la quota associativa {ANNO_QUOTA} di {IMPORTO}.\nTi chiediamo di regolarizzarla entro il {TERMINE}. Dopo questa data il consiglio direttivo potrà deliberare la decadenza da socio, come prevede lo statuto.\n\nSe hai già pagato o vuoi spiegare la tua situazione, scrivici.";

    public bool $attiva;

    /** Giorni dopo la scadenza della quota da cui si può mandare il preavviso. */
    public int $giorni_ritardo;

    /** Giorni concessi dal preavviso per pagare. */
    public int $giorni_termine;

    /** Articolo dello statuto, riportato nella bozza di delibera. */
    public string $articolo;

    public string $testo;

    public static function group(): string
    {
        return 'morosita';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $giorni = fn (string $campo, int $predefinito): int => is_numeric($valori[$campo] ?? null) ? max(1, min(1000, (int) $valori[$campo])) : $predefinito;
        $testo = is_string($valori['testo'] ?? null) ? trim($valori['testo']) : '';

        return [
            'attiva' => (bool) ($valori['attiva'] ?? false),
            'giorni_ritardo' => $giorni('giorni_ritardo', 90),
            'giorni_termine' => $giorni('giorni_termine', 30),
            'articolo' => is_string($valori['articolo'] ?? null) ? mb_substr(trim($valori['articolo']), 0, 100) : '',
            'testo' => $testo !== '' ? mb_substr($testo, 0, 5000) : self::TESTO,
        ];
    }
}
