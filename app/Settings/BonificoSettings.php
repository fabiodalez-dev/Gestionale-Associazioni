<?php

namespace App\Settings;

/** Bonifico per le quote: coordinate mostrate nella pagina di pagamento e nei promemoria. */
class BonificoSettings extends ImpostazioniAssociazione
{
    public bool $attivo;

    public string $iban;

    /** Vuoto = nome dell'associazione. */
    public string $intestatario;

    public static function group(): string
    {
        return 'bonifico';
    }

    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $testo = fn (string $campo): string => is_string($valori[$campo] ?? null) ? trim($valori[$campo]) : '';

        return [
            'attivo' => (bool) ($valori['attivo'] ?? false),
            'iban' => strtoupper((string) preg_replace('/\s+/', '', $testo('iban'))),
            'intestatario' => mb_substr($testo('intestatario'), 0, 70),
        ];
    }
}
