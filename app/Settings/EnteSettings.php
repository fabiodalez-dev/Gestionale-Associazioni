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

    /**
     * Esercizio non solare: mese di inizio e primo esercizio (anno di fine) in
     * cui vale; vuoto = anno solare. Si legge con CalendarioEsercizi.
     * Niente tag var: la libreria delle impostazioni non conosce le array shape.
     *
     * @phpstan-var list<array{anno: int, mese: int}>
     */
    public array $esercizio_cambi;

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
        $cambi = [];
        foreach (is_array($valori['esercizio_cambi'] ?? null) ? $valori['esercizio_cambi'] : [] as $cambio) {
            $anno = (int) ($cambio['anno'] ?? 0);
            $cambi[$anno] = ['anno' => $anno, 'mese' => max(1, min(12, (int) ($cambio['mese'] ?? 1)))];
        }
        ksort($cambi);

        return [
            'tipo' => array_key_exists((string) ($valori['tipo'] ?? ''), self::TIPI) ? (string) $valori['tipo'] : '',
            'personalita_giuridica' => filter_var($valori['personalita_giuridica'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'esercizio_cambi' => array_values($cambi),
        ];
    }
}
