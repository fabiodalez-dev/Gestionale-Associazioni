<?php

namespace App\Services\Moduli;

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
