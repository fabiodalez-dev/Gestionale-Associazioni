<?php

namespace App\Support;

/**
 * Forma canonica di un numero di telefono per la ricerca (issue #73):
 * '333 12 34 567', '+39 333 1234567', '0039 3331234567' e '3331234567'
 * diventano tutti '3331234567'.
 *
 * Tengo solo le cifre e tolgo il prefisso internazionale italiano:
 * - sempre quando è scritto in forma esplicita ('+39' o '0039' all'inizio):
 *   nessun numero italiano comincia per 00, e il '+' dice che segue un
 *   prefisso; vale anche per i numeri parziali ('+39 333 1234' cerca
 *   '3331234') e per i fissi brevi ('+39 06 12345' diventa '0612345');
 * - senza '+' né '00', solo quando il numero supera le 10 cifre: un
 *   cellulare o un fisso italiano senza prefisso non supera mai le 10 cifre
 *   (fissi da 6 a 11 con lo 0 iniziale, che però non inizia mai per 39),
 *   quindi un numero che comincia per 39 e ha 10 cifre o meno resta com'è.
 */
final class Telefono
{
    public static function normalizza(?string $telefono): ?string
    {
        $cifre = preg_replace('/\D+/', '', (string) $telefono) ?? '';

        if ($cifre === '') {
            return null;
        }

        // '+39', '(+39)', '0039', '(0039)' all'inizio, con spazi qualsiasi
        $prefissoEsplicito = preg_match('/^[\s(]*(\+|00)\s*39/', (string) $telefono) === 1;

        if (str_starts_with($cifre, '0039') && ($prefissoEsplicito || strlen($cifre) > 10)) {
            $cifre = substr($cifre, 4);
        } elseif (str_starts_with($cifre, '39') && ($prefissoEsplicito || strlen($cifre) > 10)) {
            $cifre = substr($cifre, 2);
        }

        return $cifre === '' ? null : $cifre;
    }
}
