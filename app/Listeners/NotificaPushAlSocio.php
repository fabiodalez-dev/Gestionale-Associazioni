<?php

namespace App\Listeners;

use App\Models\Socio;
use App\Services\Comunicazione\NotifichePush;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Events\NotificationSent;
use Symfony\Component\Mime\Email;

/**
 * Ogni email automatica a un socio arriva anche come notifica push sui
 * dispositivi in cui le ha attivate. Porta solo l'oggetto dell'email.
 */
class NotificaPushAlSocio
{
    public function __construct(private readonly NotifichePush $push) {}

    public function handle(NotificationSent $evento): void
    {
        $messaggio = $evento->response instanceof SentMessage ? $evento->response->getOriginalMessage() : null;
        if ($evento->channel === 'mail' && $evento->notifiable instanceof Socio && $messaggio instanceof Email) {
            $this->push->accoda($evento->notifiable, (string) $messaggio->getSubject());
        }
    }
}
