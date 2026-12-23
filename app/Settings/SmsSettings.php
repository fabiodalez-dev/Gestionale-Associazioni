<?php

namespace App\Settings;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Invio di SMS con l'account Twilio dell'associazione.
 */
class SmsSettings extends ImpostazioniAssociazione
{
    public string $account;

    /** Token cifrato con Crypt::encryptString. */
    public ?string $token_cifrato;

    /** Numero o nome che appare come mittente. */
    public string $mittente;

    public static function group(): string
    {
        return 'sms';
    }

    public static function colonne(): array
    {
        return [];
    }

    public function configurata(): bool
    {
        return $this->account !== '' && $this->mittente !== '' && $this->token() !== null;
    }

    public function token(): ?string
    {
        try {
            return filled($this->token_cifrato) ? Crypt::decryptString((string) $this->token_cifrato) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    protected static function normalizza(array $valori): array
    {
        $testo = fn (string $k) => is_string($valori[$k] ?? null) ? trim($valori[$k]) : '';

        return ['account' => $testo('account'), 'token_cifrato' => $testo('token_cifrato') ?: null, 'mittente' => $testo('mittente')];
    }
}
