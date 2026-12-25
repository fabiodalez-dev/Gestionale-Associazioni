<?php

namespace App\Notifications\VolontariTurni;

use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Passaggio di un turno da un volontario a un altro: a chi lo lascia, a chi lo prende e all'organizzazione. */
class ScambioTurnoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Associazione $associazione,
        public readonly string $oggetto,
        public readonly string $testo,
        public readonly string $url,
    ) {}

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
            ->subject($this->oggetto)
            ->greeting('Ciao,')
            ->line($this->testo)
            ->action('Apri il turno', $this->url)
            ->salutation('— '.config('app.name')), $this->associazione, $notifiable instanceof Socio ? $notifiable : null);
    }
}
