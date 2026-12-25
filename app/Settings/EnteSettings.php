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

    /** Regime fiscale delle attività commerciali: lo si sceglie con il consulente. */
    public const REGIMI = [
        'nessuna' => 'Nessuna attività commerciale',
        'forfettario' => 'Forfettario per ODV e APS (art. 86 del Codice del Terzo settore)',
        'legge_398' => 'Legge 398/1991, per associazioni e società sportive',
        'altro' => 'Altro regime',
    ];

    /** Sezione del RUNTS, vuoto finché nessuno la indica. */
    public string $tipo;

    public bool $personalita_giuridica;

    /** Chiave di REGIMI, vuoto finché nessuno lo indica. */
    public string $regime_fiscale;

    /** Valore di un'ora di volontariato per le mansioni senza una tariffa loro. */
    public ?string $valore_ora_volontario;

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
            'regime_fiscale' => array_key_exists((string) ($valori['regime_fiscale'] ?? ''), self::REGIMI) ? (string) $valori['regime_fiscale'] : '',
            'valore_ora_volontario' => (float) ($valori['valore_ora_volontario'] ?? 0) > 0 ? number_format((float) $valori['valore_ora_volontario'], 2, '.', '') : null,
            'esercizio_cambi' => array_values($cambi),
        ];
    }
}
