<?php

namespace App\Settings;

use App\Models\Associazione;
use App\Models\Tessera;

/**
 * Tesseramento dell'associazione: scadenza delle tessere, preavviso, testo
 * dell'email di scadenza e step dei promemoria di rinnovo.
 */
class TesseramentoSettings extends ImpostazioniAssociazione
{
    public const GIORNI_PREAVVISO_DEFAULT = 30;

    /**
     * 'solare' (31 dicembre), 'annuale' (365 giorni dall'emissione),
     * 'stagione' (fine della stagione sportiva, solo in modalità ASD/SSD:
     * spenta la modalità vale come 'solare', vedi AnnoSociale) o 'sociale'
     * (anno che comincia nel giorno e mese qui sotto, issue #220).
     */
    public string $tipo_scadenza_default;

    /** Inizio dell'anno sociale: contano solo con il tipo 'sociale'. */
    public int $anno_sociale_giorno;

    public int $anno_sociale_mese;

    /** Giorni prima della scadenza da cui una tessera è "in scadenza". */
    public int $giorni_notifica_scadenza;

    public ?string $template_email_scadenza;

    /** @var list<int>|null Giorni prima della scadenza per i promemoria (null = default). */
    public ?array $promemoria_rinnovo_config;

    public static function group(): string
    {
        return 'tesseramento';
    }

    /** Giorno e mese non hanno una colonna su associazioni. */
    public static function colonne(): array
    {
        return array_values(array_diff(static::proprieta(), ['anno_sociale_giorno', 'anno_sociale_mese']));
    }

    /** Un giorno che c'è in ogni anno: il 2027 non è bisestile, quindi il 29 febbraio resta fuori. */
    public static function inizioValido(int $giorno, int $mese): bool
    {
        return checkdate($mese, $giorno, 2027);
    }

    public function scadenzaAnnuale(): bool
    {
        return $this->tipo_scadenza_default === Tessera::TIPO_SCADENZA_ANNUALE;
    }

    /**
     * Step dei promemoria di rinnovo, decrescenti.
     *
     * @return list<int>
     */
    public function promemoriaRinnovoSteps(): array
    {
        $steps = $this->promemoria_rinnovo_config ?: Associazione::PROMEMORIA_RINNOVO_DEFAULT;
        $steps = array_values(array_unique(array_map('intval', $steps)));
        rsort($steps);

        return $steps;
    }

    protected static function normalizza(array $valori): array
    {
        $tipo = $valori['tipo_scadenza_default'] ?? null;
        $giorni = (int) ($valori['giorni_notifica_scadenza'] ?? 0);
        $promemoria = $valori['promemoria_rinnovo_config'] ?? null;
        $inizio = [(int) ($valori['anno_sociale_giorno'] ?? 1), (int) ($valori['anno_sociale_mese'] ?? 1)];
        [$giornoInizio, $meseInizio] = self::inizioValido(...$inizio) ? $inizio : [1, 1];

        return [
            'tipo_scadenza_default' => in_array($tipo, Tessera::TIPI_SCADENZA, true)
                ? $tipo
                : Tessera::TIPO_SCADENZA_SOLARE,
            'anno_sociale_giorno' => $giornoInizio,
            'anno_sociale_mese' => $meseInizio,
            'giorni_notifica_scadenza' => $giorni > 0 ? $giorni : self::GIORNI_PREAVVISO_DEFAULT,
            'template_email_scadenza' => filled($valori['template_email_scadenza'] ?? null)
                ? (string) $valori['template_email_scadenza']
                : null,
            'promemoria_rinnovo_config' => is_array($promemoria) && $promemoria !== []
                ? array_values(array_map('intval', $promemoria))
                : null,
        ];
    }
}
