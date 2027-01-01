<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Le date con l'ora scritte a mano (eventi, riunioni, turni, spazi…) si
 * salvano come ora italiana senza fuso, mentre l'applicazione lavora in UTC.
 * created_at e gli altri istanti segnati dal sistema sono invece UTC veri:
 * per quelli queste funzioni non servono.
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
}
