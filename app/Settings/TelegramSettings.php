<?php

namespace App\Settings;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/** Canale Telegram dell'associazione, con il bot che ci scrive (#288). */
class TelegramSettings extends ImpostazioniAssociazione
{
    public bool $attivo;

    /** @nome del canale, o -100… per un canale privato. */
    public string $canale;

    /** Token del bot cifrato con Crypt::encryptString; mai rimostrato. */
    public ?string $token_cifrato;

    public static function group(): string
    {
        return 'telegram';
    }

    public static function colonne(): array
    {
        return [];
    }

    public function configurato(): bool
    {
        return $this->canale !== '' && $this->token() !== null;
    }

    public function attivoEConfigurato(): bool
    {
        return $this->attivo && $this->configurato();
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

        return [
            'attivo' => filter_var($valori['attivo'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'canale' => $testo('canale'),
            'token_cifrato' => $testo('token_cifrato') ?: null,
        ];
    }
}
