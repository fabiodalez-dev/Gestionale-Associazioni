<?php

namespace App\Settings;

use App\Models\Carnet;

/**
 * Carnet di ingressi (#102, #115): quando un carnet è "in esaurimento" nella
 * scheda del socio e in bacheca. Lo è con pochi ingressi rimasti, oppure
 * quando scade entro pochi giorni e ha ancora ingressi da usare, anche molti.
 */
class CarnetSettings extends ImpostazioniAssociazione
{
    public const SOGLIA_INGRESSI_DEFAULT = 2;

    public const GIORNI_SCADENZA_DEFAULT = 7;

    public const SOGLIA_INGRESSI_MAX = 99;

    public const GIORNI_SCADENZA_MAX = 365;

    /** Ingressi rimasti da cui il carnet è in esaurimento (0 = solo i carnet esauriti). */
    public int $soglia_ingressi;

    /** Giorni alla scadenza entro cui un carnet con ingressi residui è in esaurimento (0 = mai per la scadenza). */
    public int $giorni_scadenza;

    public static function group(): string
    {
        return 'carnet';
    }

    /** Nessuna colonna corrispondente su `associazioni`. */
    public static function colonne(): array
    {
        return [];
    }

    /** Il carnet ha pochi ingressi rimasti (anche nessuno). */
    public function pochiIngressi(Carnet $carnet): bool
    {
        return $carnet->ingressiRimasti() <= $this->soglia_ingressi;
    }

    /** Il carnet scade entro giorni_scadenza giorni e ha ancora ingressi da usare. */
    public function scadePresto(Carnet $carnet): bool
    {
        return $this->giorni_scadenza > 0
            && $carnet->data_scadenza !== null
            && ! $carnet->isEsaurito()
            && $carnet->data_scadenza->copy()->startOfDay()->lte(now()->startOfDay()->addDays($this->giorni_scadenza));
    }

    protected static function normalizza(array $valori): array
    {
        $intero = function (mixed $valore, int $default, int $massimo): int {
            if (! is_numeric($valore) || (int) $valore < 0 || (int) $valore > $massimo) {
                return $default;
            }

            return (int) $valore;
        };

        return [
            'soglia_ingressi' => $intero($valori['soglia_ingressi'] ?? null, self::SOGLIA_INGRESSI_DEFAULT, self::SOGLIA_INGRESSI_MAX),
            'giorni_scadenza' => $intero($valori['giorni_scadenza'] ?? null, self::GIORNI_SCADENZA_DEFAULT, self::GIORNI_SCADENZA_MAX),
        ];
    }
}
