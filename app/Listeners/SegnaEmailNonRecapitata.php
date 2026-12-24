<?php

namespace App\Listeners;

use App\Models\Socio;
use App\Services\Email\MancatiRecapiti;
use Illuminate\Notifications\Events\NotificationFailed;
use Throwable;

/** Il server di posta ha rifiutato l'indirizzo del socio durante una notifica. */
class SegnaEmailNonRecapitata
{
    public function __construct(private readonly MancatiRecapiti $recapiti) {}

    public function handle(NotificationFailed $evento): void
    {
        $errore = $evento->data['exception'] ?? null;
        if ($evento->channel === 'mail' && $evento->notifiable instanceof Socio && $errore instanceof Throwable) {
            $this->recapiti->daInvio($evento->notifiable, (string) $evento->notifiable->email, $errore->getMessage());
        }
    }
}
