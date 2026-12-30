<?php

namespace App\Support;

use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;

/**
 * Un'email che non parte si riprova da sola nei minuti dopo (#414), non la
 * notte: chi la riceve la trova ancora utile. Vale per ogni notifica e ogni
 * mail in coda, plugin compresi, che non dica da sé quante volte riprovare.
 * Finiti i tentativi resta tra i job falliti, da rilanciare a mano.
 */
final class RitentativiEmail
{
    public const TENTATIVI = 4;

    /** Secondi prima del secondo, del terzo e del quarto tentativo: 21 minuti in tutto. */
    public const ATTESE = [60, 300, 900];

    public static function registra(): void
    {
        Queue::createPayloadUsing(function (?string $connessione, ?string $coda, array $payload): array {
            $job = $payload['data']['command'] ?? null;
            if (! $job instanceof SendQueuedNotifications && ! $job instanceof SendQueuedMailable) {
                return [];
            }

            return array_filter([
                'maxTries' => $payload['maxTries'] === null ? self::TENTATIVI : null,
                'backoff' => $payload['backoff'] === null ? implode(',', self::ATTESE) : null,
            ], fn (int|string|null $v): bool => $v !== null);
        });
    }
}
