<?php

namespace App\Settings;

/**
 * Che ente è l'associazione: da qui dipendono le soglie di legge da seguire.
 */
class EnteSettings extends ImpostazioniAssociazione
{
    public const TIPI = [
        'odv' => 'Organizzazione di volontariato (ODV)',
        'aps' => 'Associazione di promozione sociale (APS)',
        'ets' => 'Altro ente del Terzo settore iscritto al RUNTS',
        'altro' => 'Non iscritta al RUNTS',
    ];

    /** Sezione del RUNTS, vuoto finché nessuno la indica. */
    public string $tipo;

    public bool $personalita_giuridica;

    public static function group(): string
    {
        return 'ente';
    }

    public static function colonne(): array
    {
        return [];
    }

    public function terzoSettore(): bool
    {
        return in_array($this->tipo, ['odv', 'aps', 'ets'], true);
    }

    protected static function normalizza(array $valori): array
    {
        return [
            'tipo' => array_key_exists((string) ($valori['tipo'] ?? ''), self::TIPI) ? (string) $valori['tipo'] : '',
            'personalita_giuridica' => filter_var($valori['personalita_giuridica'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
