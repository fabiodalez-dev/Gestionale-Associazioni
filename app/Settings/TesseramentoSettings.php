<?php

namespace App\Settings;

use App\Models\Associazione;
use App\Models\Tessera;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Tesseramento dell'associazione: scadenza delle tessere, preavviso, testo
 * dell'email di scadenza e step dei promemoria di rinnovo.
 */
class TesseramentoSettings extends ImpostazioniAssociazione
{
    public const GIORNI_PREAVVISO_DEFAULT = 30;

    /** Settembre: la stagione sportiva più comune (settembre-agosto). */
    public const MESE_INIZIO_STAGIONE_DEFAULT = 9;

    /**
     * 'solare' (31 dicembre), 'annuale' (365 giorni dall'emissione) o
     * 'stagione' (fine della stagione sportiva, vedi mese_inizio_stagione).
     */
    public string $tipo_scadenza_default;

    /** Mese (1-12) in cui inizia la stagione sportiva, per il tipo 'stagione'. */
    public int $mese_inizio_stagione;

    /** Giorni prima della scadenza da cui una tessera è "in scadenza". */
    public int $giorni_notifica_scadenza;

    public ?string $template_email_scadenza;

    /** @var list<int>|null Giorni prima della scadenza per i promemoria (null = default). */
    public ?array $promemoria_rinnovo_config;

    public static function group(): string
    {
        return 'tesseramento';
    }

    /**
     * Il mese di inizio stagione non ha una colonna su `associazioni`: vive
     * solo nella tabella settings.
     */
    public static function colonne(): array
    {
        return array_values(array_diff(parent::colonne(), ['mese_inizio_stagione']));
    }

    public function scadenzaAnnuale(): bool
    {
        return $this->tipo_scadenza_default === Tessera::TIPO_SCADENZA_ANNUALE;
    }

    public function scadenzaStagione(): bool
    {
        return $this->tipo_scadenza_default === Tessera::TIPO_SCADENZA_STAGIONE;
    }

    /**
     * Anno di tesseramento in corso alla data indicata (default oggi): l'anno
     * solare, oppure con la stagione sportiva l'anno in cui è iniziata la
     * stagione in corso (stagione da settembre: il 10 marzo 2027 è ancora
     * la stagione 2026, cioè 2026/2027).
     */
    public function annoTesseramento(?CarbonInterface $data = null): int
    {
        $data ??= now();

        if (! $this->scadenzaStagione()) {
            return (int) $data->year;
        }

        return $data->month >= $this->mese_inizio_stagione ? (int) $data->year : (int) $data->year - 1;
    }

    /**
     * Ultimo giorno della stagione che inizia nell'anno indicato: il giorno
     * prima dell'inizio della stagione successiva (stagione 2026 da
     * settembre → 31 agosto 2027; da gennaio → 31 dicembre 2026).
     */
    public static function fineStagione(int $annoInizio, int $meseInizio): Carbon
    {
        return Carbon::create($annoInizio + 1, $meseInizio, 1)->subDay()->startOfDay();
    }

    /**
     * Stagione e anno sportivo da mostrare (es. "2026/2027"); con gli altri
     * tipi di scadenza l'anno da solo.
     */
    public function etichettaAnno(int $anno): string
    {
        return $this->scadenzaStagione() && $this->mese_inizio_stagione > 1
            ? $anno.'/'.($anno + 1)
            : (string) $anno;
    }

    /**
     * Etichetta dell'anno di tesseramento in corso (es. "2026/2027" a marzo
     * 2027 con la stagione da settembre, "2027" con la scadenza solare).
     */
    public function etichettaAnnoCorrente(): string
    {
        return $this->etichettaAnno($this->annoTesseramento());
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
        $mese = (int) ($valori['mese_inizio_stagione'] ?? 0);

        return [
            'tipo_scadenza_default' => in_array($tipo, Tessera::TIPI_SCADENZA, true)
                ? $tipo
                : Tessera::TIPO_SCADENZA_SOLARE,
            'mese_inizio_stagione' => $mese >= 1 && $mese <= 12 ? $mese : self::MESE_INIZIO_STAGIONE_DEFAULT,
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
