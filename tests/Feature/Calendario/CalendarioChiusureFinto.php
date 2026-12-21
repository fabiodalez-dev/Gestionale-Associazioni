<?php

namespace Tests\Feature\Calendario;

use App\Models\Sede;
use App\Services\Calendario\CalendarioAperture;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;

/**
 * Calendario finto per i test (#35): chiuso nei giorni per cui la regola
 * restituisce un motivo, senza festività né tabella chiusure.
 */
class CalendarioChiusureFinto extends CalendarioAperture
{
    /** @param  Closure(CarbonImmutable, ?string): ?string  $regola  giorno, sede => motivo o null */
    public function __construct(private readonly Closure $regola) {}

    public static function chiusoLaDomenica(): self
    {
        return new self(fn (CarbonImmutable $giorno) => $giorno->isSunday() ? 'Domenica' : null);
    }

    public function giorniChiusi(CarbonInterface $da, CarbonInterface $a, Sede|string|null $sede = null, ?string $associazioneId = null): array
    {
        $sedeId = $sede instanceof Sede ? $sede->id : $sede;
        $chiusi = [];
        for ($giorno = CarbonImmutable::instance($da)->startOfDay(); $giorno->lte(CarbonImmutable::instance($a)->startOfDay()); $giorno = $giorno->addDay()) {
            $motivo = ($this->regola)($giorno, $sedeId);
            if ($motivo !== null) {
                $chiusi[$giorno->toDateString()] = $motivo;
            }
        }

        return $chiusi;
    }
}
