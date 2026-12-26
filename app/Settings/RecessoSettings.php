<?php

namespace App\Settings;

/** Dimissioni online: spente finché l'associazione non le accende. I testi li scrive lei, dal suo statuto. */
class RecessoSettings extends ImpostazioniAssociazione
{
    public bool $attivo;

    /** Mostrato a chi chiede: quota in corso, restituzioni, cosa succede dopo. */
    public ?string $testo;

    /** Da quando vale il recesso: lo legge il socio e lo ricorda alla segreteria quando registra. */
    public ?string $regola_data;

    public static function group(): string
    {
        return 'recesso';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $testo = fn (string $campo): ?string => filled($valori[$campo] ?? null) ? trim((string) $valori[$campo]) : null;

        return [
            'attivo' => filter_var($valori['attivo'] ?? false, FILTER_VALIDATE_BOOLEAN) && $testo('testo') !== null,
            'testo' => $testo('testo'),
            'regola_data' => $testo('regola_data'),
        ];
    }
}
