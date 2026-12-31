<?php

namespace App\Support;

/** Un punto scritto in una casella sola, come lo copiano le mappe: «45.464200, 9.190000». */
final class Coordinate
{
    /** Da come le scrive una persona alla forma con cui si salvano, con sei decimali; null se non sono coordinate. */
    public static function leggi(string $testo): ?string
    {
        $testo = trim($testo);
        // Con il punto decimale basta la virgola in mezzo; con la virgola decimale serve anche uno spazio, o il punto e virgola
        if (preg_match('/^([+-]?\d{1,2}(?:\.\d{1,15})?)\s*(?:;|,|\s)\s*([+-]?\d{1,3}(?:\.\d{1,15})?)$/', $testo, $m) !== 1
            && preg_match('/^([+-]?\d{1,2}(?:,\d{1,15})?)(?:\s*;\s*|,?\s+)([+-]?\d{1,3}(?:,\d{1,15})?)$/', $testo, $m) !== 1) {
            return null;
        }
        // «45,46» può essere una latitudine sola: non si indovina
        if (preg_match('/^[+-]?\d+,[+-]?\d+$/', $testo) === 1) {
            return null;
        }
        [$lat, $lon] = [(float) str_replace(',', '.', $m[1]), (float) str_replace(',', '.', $m[2])];

        return abs($lat) > 90 || abs($lon) > 180 ? null : number_format($lat, 6, '.', '').', '.number_format($lon, 6, '.', '');
    }

    /** Link alla mappa: niente mappe incorporate, così nessuno riceve l'indirizzo di chi guarda la pagina. */
    public static function mappa(string $coordinate): string
    {
        [$lat, $lon] = explode(', ', $coordinate);

        return "https://www.openstreetmap.org/?mlat={$lat}&mlon={$lon}#map=16/{$lat}/{$lon}";
    }
}
