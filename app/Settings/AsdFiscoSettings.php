<?php

namespace App\Settings;

use App\Models\Quota;

/**
 * Impostazioni fiscali della modalità ASD/SSD (issue #83, fase 6): nota per
 * la detrazione delle spese sportive dei ragazzi, piede delle ricevute,
 * scorporo dell'IVA per le attività commerciali.
 *
 * Il gestionale non dà indicazioni fiscali: i testi partono vuoti (il piede
 * dalla frase già stampata sulle ricevute) e la pagina delle configurazioni
 * li segnala come da far verificare al consulente. Gruppo nuovo senza
 * colonne su `associazioni`, come AsdSettings.
 */
class AsdFiscoSettings extends ImpostazioniAssociazione
{
    public const NATURA_ISTITUZIONALE = 'istituzionale';

    public const NATURA_COMMERCIALE = 'commerciale';

    /** @var array<string, string> */
    public const NATURE = [
        self::NATURA_ISTITUZIONALE => 'Istituzionale',
        self::NATURA_COMMERCIALE => 'Commerciale',
    ];

    /** Piede stampato sulle ricevute prima della fase 6 (e su quelle già emesse). */
    public const PIEDE_PREDEFINITO = "Documento non valido ai fini fiscali se non accompagnato dalle registrazioni contabili dell'associazione.";

    /**
     * Segnaposto della nota di detrazione, con la descrizione mostrata nel
     * form. Letta dalla vista delle configurazioni.
     *
     * @api
     */
    public const SEGNAPOSTO = [
        '{intestatario}' => 'nome e cognome del socio',
        '{codice_fiscale}' => 'codice fiscale del socio',
        '{pagante}' => 'chi ha pagato (es. il genitore), o il socio',
        '{importo}' => 'importo pagato',
        '{anno}' => 'anno del pagamento',
    ];

    public const ETA_MIN_DEFAULT = 5;

    public const ETA_MAX_DEFAULT = 18;

    /** @var list<string> */
    public const CATEGORIE_DEFAULT = [Quota::CATEGORIA_CORSO, Quota::CATEGORIA_CARNET];

    /** @var list<string> */
    public const METODI_ESCLUSI_DEFAULT = ['contanti'];

    /**
     * Metodi di pagamento delle quote che si possono escludere dalla nota.
     *
     * @var array<string, string>
     */
    public const METODI = [
        'contanti' => 'Contanti',
        'bonifico' => 'Bonifico',
        'carta' => 'Carta',
        'altro' => 'Altro',
        'stripe' => 'Stripe',
        'paypal' => 'PayPal',
    ];

    public const ALIQUOTA_DEFAULT = 22.0;

    /**
     * Aliquote proposte per le categorie commerciali della prima nota; 0
     * vuole un codice di esenzione (NATURE_IVA).
     *
     * @var list<int>
     */
    public const ALIQUOTE_IVA = [22, 10, 5, 4, 0];

    /**
     * Sottoinsieme dei codici "Natura" della fattura elettronica per le
     * operazioni senza IVA più frequenti in un'associazione. Restano fuori
     * esportazioni (N3.1–N3.5), inversione contabile (N6.x) e IVA assolta in
     * un altro Stato UE (N7).
     *
     * @var array<string, string>
     */
    public const NATURE_IVA = [
        'N1' => 'N1 — Escluse ex art. 15',
        'N2.1' => 'N2.1 — Non soggette (artt. da 7 a 7-septies)',
        'N2.2' => 'N2.2 — Non soggette, altri casi',
        'N3.6' => 'N3.6 — Non imponibili, altre operazioni',
        'N4' => 'N4 — Esenti (art. 10)',
        'N5' => 'N5 — Regime del margine',
    ];

    public const LUNGHEZZA_MASSIMA_TESTO = 2000;

    /** Stampa la nota per la detrazione sulle ricevute che rispettano le condizioni. */
    public bool $detrazione_attiva;

    /** Testo della nota con i segnaposto; vuoto = nessuna nota. */
    public string $detrazione_testo;

    /** Età minima del socio alla data del pagamento (anni compiuti). */
    public int $detrazione_eta_min;

    /** Età massima del socio alla data del pagamento (anni compiuti). */
    public int $detrazione_eta_max;

    /** @var list<string> Categorie di quota (Quota::CATEGORIE) per cui vale la nota. */
    public array $detrazione_categorie;

    /** @var list<string> Metodi di pagamento per cui la nota non si stampa. */
    public array $detrazione_metodi_esclusi;

    /** Piede delle ricevute; vuoto = nessuna frase. */
    public string $ricevuta_piede;

    /** Scorporo dell'IVA sulle ricevute delle quote commerciali (serve la partita IVA). */
    public bool $iva_attiva;

    /** Aliquota usata quando la quota non ne ha una propria. */
    public float $aliquota_iva_default;

    /** Nota stampata sulle ricevute delle quote commerciali; vuota = nessuna nota. */
    public string $nota_commerciale;

    public static function group(): string
    {
        return 'asd_fisco';
    }

    /** Nessuna colonna corrispondente su `associazioni`. */
    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $min = $valori['detrazione_eta_min'] ?? null;
        $max = $valori['detrazione_eta_max'] ?? null;
        $min = is_numeric($min) ? max(0, min(120, (int) $min)) : self::ETA_MIN_DEFAULT;
        $max = is_numeric($max) ? max(0, min(120, (int) $max)) : self::ETA_MAX_DEFAULT;
        if ($max < $min) {
            [$min, $max] = [$max, $min];
        }

        $aliquota = $valori['aliquota_iva_default'] ?? null;
        if (is_string($aliquota)) {
            $aliquota = str_replace(',', '.', trim($aliquota));
        }
        // Arrotondata prima dei limiti: 0.001 diventerebbe 0 dopo il controllo
        $aliquota = is_numeric($aliquota) ? round((float) $aliquota, 2) : null;

        $piede = $valori['ricevuta_piede'] ?? null;

        return [
            'detrazione_attiva' => filter_var($valori['detrazione_attiva'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'detrazione_testo' => self::testo($valori['detrazione_testo'] ?? null),
            'detrazione_eta_min' => $min,
            'detrazione_eta_max' => $max,
            'detrazione_categorie' => self::elenco($valori['detrazione_categorie'] ?? null, array_keys(Quota::CATEGORIE), self::CATEGORIE_DEFAULT),
            'detrazione_metodi_esclusi' => self::elenco($valori['detrazione_metodi_esclusi'] ?? null, array_keys(self::METODI), self::METODI_ESCLUSI_DEFAULT),
            // Mai salvato: la frase di sempre. Salvato vuoto: nessuna frase
            'ricevuta_piede' => $piede === null ? self::PIEDE_PREDEFINITO : self::testo($piede),
            'iva_attiva' => filter_var($valori['iva_attiva'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'aliquota_iva_default' => $aliquota !== null && $aliquota > 0 && $aliquota < 100
                ? $aliquota
                : self::ALIQUOTA_DEFAULT,
            'nota_commerciale' => self::testo($valori['nota_commerciale'] ?? null),
        ];
    }

    private static function testo(mixed $valore): string
    {
        return is_string($valore) ? trim(mb_substr(str_replace("\r\n", "\n", $valore), 0, self::LUNGHEZZA_MASSIMA_TESTO)) : '';
    }

    /**
     * Sottoinsieme dei valori ammessi; null (mai salvato) vale il default.
     *
     * @param  list<string>  $ammessi
     * @param  list<string>  $default
     * @return list<string>
     */
    private static function elenco(mixed $valore, array $ammessi, array $default): array
    {
        if ($valore === null) {
            return $default;
        }

        if (! is_array($valore)) {
            return [];
        }

        return array_values(array_intersect($ammessi, array_map('strval', array_filter($valore, 'is_scalar'))));
    }
}
