<?php

namespace App\Notifications\Adempimenti;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avviso al responsabile safeguarding. Non riporta il contenuto: l'email non è
 * un canale riservato.
 */
class SegnalazioneRicevutaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Associazione $associazione) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return TenantNotificationMailer::applica((new MailMessage)
            ->subject('Nuova segnalazione riservata')
            ->greeting('Ciao,')
            ->line('dal sito di '.$this->associazione->nome.' è arrivata una segnalazione per il responsabile safeguarding. Puoi leggerla solo tu, dal gestionale.')
            ->action('Leggi la segnalazione', route('safeguarding.segnalazioni')), $this->associazione);
    }
}
