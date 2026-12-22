<?php

namespace App\Notifications\Moduli;

use App\Models\FirmaDocumento;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Invito a leggere e firmare un documento.
 */
class DocumentoDaFirmareNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public FirmaDocumento $firma) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $richiesta = $this->firma->richiesta;
        $messaggio = (new MailMessage)
            ->subject('Da firmare: '.$richiesta?->titolo)
            ->greeting('Ciao '.$this->firma->socio?->nome.',')
            ->line($this->firma->associazione?->nome.' ti chiede di leggere e firmare «'.$richiesta?->titolo.'» entro il '.$richiesta?->scade_il->format('d/m/Y').'.')
            ->action('Leggi e firma', $this->firma->link())
            ->line('Il link è personale: non inoltrarlo.');

        return $this->firma->associazione === null ? $messaggio : TenantNotificationMailer::applica($messaggio, $this->firma->associazione);
    }
}
