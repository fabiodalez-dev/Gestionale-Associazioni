<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Identificativo SEPA del creditore: paese, due cifre di controllo, tre
 * caratteri liberi (esclusi dal controllo) e codice nazionale.
 */
class IdentificativoCreditore implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $codice = strtoupper((string) preg_replace('/\s+/', '', is_string($value) ? $value : ''));
        $resto = 0;
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{4,31}$/', $codice) === 1) {
            foreach (str_split(substr($codice, 7).substr($codice, 0, 4)) as $carattere) {
                $resto = (int) (((string) $resto).(ctype_alpha($carattere) ? ord($carattere) - 55 : $carattere)) % 97;
            }
        }
        if ($resto !== 1) {
            $fail("L'identificativo del creditore non è valido: copialo dal contratto con la banca (comincia con IT).");
        }
    }
}
