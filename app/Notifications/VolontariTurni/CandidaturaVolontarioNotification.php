<?php

namespace App\Notifications\VolontariTurni;

use App\Models\CandidaturaVolontario;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Avvisa gli amministratori di una candidatura dal sito. I dati della persona si leggono solo nel gestionale. */
class CandidaturaVolontarioNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly CandidaturaVolontario $candidatura) {}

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
            ->subject('Nuova candidatura da volontario: '.$this->candidatura->posizione)
            ->greeting('Ciao,')
            ->line('dal sito è arrivata una candidatura per «'.$this->candidatura->posizione.'».')
            ->action('Apri la candidatura', route('volontari.candidature.show', $this->candidatura))
            ->salutation('Il gestionale'), $this->candidatura->associazione()->withoutGlobalScopes()->first());
    }
}
