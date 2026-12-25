<?php

namespace App\Settings;

/** Richieste dei soci di vedere i libri sociali: spente finché l'associazione non le accende. */
class ConsultazioneSettings extends ImpostazioniAssociazione
{
    public bool $attiva;

    /** Giorni per rispondere secondo lo statuto; null: nessun termine da mostrare. */
    public ?int $giorni_risposta;

    /** Se vero, dei verbali si può dare una copia a tempo oltre all'appuntamento. */
    public bool $copia_ammessa;

    public int $giorni_copia;

    /** Dove e quando si consultano i libri, mostrato al socio. */
    public ?string $istruzioni;

    public static function group(): string
    {
        return 'consultazione';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        return [
            'attiva' => filter_var($valori['attiva'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'giorni_risposta' => filled($valori['giorni_risposta'] ?? null) ? max(1, (int) $valori['giorni_risposta']) : null,
            'copia_ammessa' => filter_var($valori['copia_ammessa'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'giorni_copia' => min(60, max(1, (int) ($valori['giorni_copia'] ?? 7))),
            'istruzioni' => filled($valori['istruzioni'] ?? null) ? (string) $valori['istruzioni'] : null,
        ];
    }
}
