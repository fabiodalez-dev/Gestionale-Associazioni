<?php

namespace App\Listeners;

use App\Models\Socio;
use App\Services\Comunicazione\NotifichePush;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * Ogni email automatica a un socio arriva anche come notifica push sui
 * dispositivi in cui le ha attivate. Porta solo l'oggetto dell'email.
 */
class NotificaPushAlSocio
{
    public function __construct(private readonly NotifichePush $push) {}

    public function handle(NotificationSent $evento): void
    {
        if ($evento->channel === 'mail' && $evento->notifiable instanceof Socio && $evento->response instanceof SentMessage) {
            $this->push->accoda($evento->notifiable, (string) $evento->response->getOriginalMessage()->getSubject());
        }
    }
}
