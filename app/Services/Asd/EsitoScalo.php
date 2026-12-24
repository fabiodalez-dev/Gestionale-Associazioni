<?php

namespace App\Services\Asd;

use App\Models\Carnet;

/**
 * Esito dello scalo di un ingresso (CarnetService): scalato, già scalato per
 * la stessa lezione o presenza, non necessario (abbonamento a periodo),
 * nessun ingresso disponibile o non applicabile (non è una lezione, modalità
 * spenta, scalo al kiosk non attivo).
 */
final class EsitoScalo
{
    public const SCALATO = 'scalato';

    /** C'è un carnet da cui scalare, non ancora fatto. */
    public const DA_SCALARE = 'da_scalare';

    public const GIA_SCALATO = 'gia_scalato';

    public const NON_NECESSARIO = 'non_necessario';

    public const NESSUN_INGRESSO = 'nessun_ingresso';

    public const NON_APPLICABILE = 'non_applicabile';

    public function __construct(
        public readonly string $esito,
        public readonly ?Carnet $carnet = null,
    ) {}

    public function scalato(): bool
    {
        return $this->esito === self::SCALATO;
    }

    public function daScalare(): bool
    {
        return $this->esito === self::DA_SCALARE;
    }

    public function senzaIngressi(): bool
    {
        return $this->esito === self::NESSUN_INGRESSO;
    }

    /** Testo per l'operatore dopo uno scalo, null negli altri casi. */
    public function messaggio(): ?string
    {
        if ($this->esito !== self::SCALATO || $this->carnet === null) {
            return null;
        }

        $residui = $this->carnet->ingressi_residui;

        return 'Ingresso scalato dal carnet «'.$this->carnet->nome.'»: '
            .match ($residui) {
                0 => 'era l\'ultimo.',
                1 => 'ne resta 1.',
                default => "ne restano {$residui}.",
            };
    }

    /** Avviso per l'operatore quando mancano gli ingressi. */
    public static function avvisoSenzaIngressi(): string
    {
        return 'Nessun ingresso disponibile: il socio non ha un carnet valido né un abbonamento al corso.';
    }
}
