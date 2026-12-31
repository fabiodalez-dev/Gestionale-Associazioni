<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * IBAN con le cifre di controllo giuste (ISO 13616, modulo 97). Gli spazi
 * sono ammessi.
 */
class Iban implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::valido($value)) {
            $fail("L'IBAN non è valido: controlla di averlo copiato per intero.");
        }
    }

    /** Senza spazi e maiuscolo, come lo vogliono le banche; null se vuoto. */
    public static function pulito(?string $iban): ?string
    {
        $pulito = strtoupper((string) preg_replace('/\s+/', '', (string) $iban));

        return $pulito === '' ? null : $pulito;
    }

    public static function mascherato(string $iban): string
    {
        return substr($iban, 0, 4).' … '.substr($iban, -4);
    }

    public static function valido(string $iban): bool
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', $iban));
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1 || (str_starts_with($iban, 'IT') && strlen($iban) !== 27)) {
            return false;
        }

        $resto = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $carattere) {
            foreach (str_split(ctype_alpha($carattere) ? (string) (ord($carattere) - 55) : $carattere) as $cifra) {
                $resto = ($resto * 10 + (int) $cifra) % 97;
            }
        }

        return $resto === 1;
    }
}
