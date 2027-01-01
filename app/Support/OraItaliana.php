<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Le date con l'ora scritte a mano (eventi, riunioni, turni, spazi…) si
 * salvano come ora italiana senza fuso, mentre l'applicazione lavora in UTC.
 * created_at e gli altri istanti segnati dal sistema sono invece UTC veri:
 * per mostrarli o sapere in che giorno cadono c'è di(), per cercarli periodo().
 */
final class OraItaliana
{
    public const FUSO = 'Europe/Rome';

    /** L'ora dell'orologio in Italia, da confrontare con le date scritte a mano al posto di now(). */
    public static function adesso(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(self::FUSO)->toDateTimeString());
    }

    /**
     * Il giorno del calendario in Italia, alla mezzanotte senza fuso come le
     * colonne di sola data: da confrontare con scadenze e date di pagamento al
     * posto di today(), che fra mezzanotte e le due è ancora il giorno prima.
     */
    public static function oggi(): CarbonImmutable
    {
        return self::adesso()->startOfDay();
    }

    /** Come oggi(), ma del tipo di today(): per i conti sulle date dove serve Carbon. */
    public static function giorno(): Carbon
    {
        return Carbon::instance(self::oggi());
    }

    /**
     * L'istante in cui oggi è cominciato in Italia: con created_at e gli altri
     * istanti veri «di oggi» vuol dire da qui in poi.
     */
    public static function mezzanotte(): Carbon
    {
        return Carbon::instance(self::istante(self::oggi())->utc());
    }

    /** L'istante vero di una data scritta a mano, con il fuso: serve quando esce dal gestionale. */
    public static function istante(DateTimeInterface $scritta): CarbonImmutable
    {
        return CarbonImmutable::instance($scritta)->shiftTimezone(self::FUSO);
    }

    /**
     * Un istante segnato dal sistema (created_at, pagata_at, checkin_at…) con
     * l'ora e il giorno che erano in Italia. Una data senza ora resta nel suo giorno.
     *
     * @return ($istante is null ? null : Carbon)
     */
    public static function di(?DateTimeInterface $istante): ?Carbon
    {
        return $istante === null ? null : Carbon::instance($istante)->timezone(self::FUSO);
    }

    /**
     * Dal primo all'ultimo istante di questi giorni in Italia, compresi: per
     * cercare fra gli istanti del sistema con whereBetween.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function periodo(DateTimeInterface|string $dal, DateTimeInterface|string $al): array
    {
        $giorno = fn (DateTimeInterface|string $data): string => is_string($data) ? $data : $data->format('Y-m-d');

        return [
            Carbon::parse($giorno($dal), self::FUSO)->startOfDay()->utc(),
            Carbon::parse($giorno($al), self::FUSO)->endOfDay()->utc(),
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} come periodo(), per un anno solare intero */
    public static function anno(int $anno): array
    {
        return self::periodo($anno.'-01-01', $anno.'-12-31');
    }
}
