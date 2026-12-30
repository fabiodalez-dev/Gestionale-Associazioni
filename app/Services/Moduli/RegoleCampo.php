<?php

namespace App\Services\Moduli;

use App\Support\Coordinate;
use Closure;
use Illuminate\Validation\Rule;

/** Regole di validazione per tipo di campo, comuni a iscrizione e moduli online. */
class RegoleCampo
{
    /**
     * @param  list<string>  $opzioni
     * @return list<mixed>
     */
    public static function perTipo(string $tipo, array $opzioni = []): array
    {
        return match ($tipo) {
            'email' => ['email', 'max:255'],
            'tel' => ['string', 'max:20'],
            'number' => ['numeric'],
            'date' => ['date'],
            'url' => ['url', 'max:500'],
            'select' => [Rule::in($opzioni)],
            'checkbox' => ['in:0,1,on,true'],
            'coordinate' => ['string', 'max:60', function (string $campo, mixed $valore, Closure $errore): void {
                if (is_string($valore) && Coordinate::leggi($valore) === null) {
                    $errore(__('Scrivi latitudine e longitudine insieme, per esempio 45.464200, 9.190000.'));
                }
            }],
            default => ['string', 'max:1000'],
        };
    }

    /**
     * Una opzione per riga, senza righe vuote.
     *
     * @return list<string>
     */
    public static function opzioni(?string $testo): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string) $testo)), fn (string $riga): bool => $riga !== ''));
    }
}
