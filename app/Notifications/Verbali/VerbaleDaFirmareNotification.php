<?php

namespace App\Notifications\Verbali;

use App\Models\VerbaleFirmatario;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Link personale per leggere un verbale e firmarlo con un codice.
 */
class VerbaleDaFirmareNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public VerbaleFirmatario $firmatario) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $verbale = $this->firmatario->verbale;
        $associazione = $this->firmatario->associazione;
        $messaggio = (new MailMessage)
            ->subject('Verbale da firmare')
            ->greeting('Ciao '.$this->firmatario->nominativo.',')
            ->line($associazione?->nome.' ti chiede di leggere e firmare «'.$verbale?->nomeCompleto().'», del '.$verbale?->data_riunione->format('d/m/Y').'.')
            ->action('Leggi e firma', $this->firmatario->link())
            ->line('Per firmare serve un codice, che ti mandiamo a questo indirizzo quando lo chiedi nella pagina.')
            ->line('Il link è personale e vale '.VerbaleFirmatario::GIORNI_LINK.' giorni: non inoltrarlo.');

        return $associazione === null ? $messaggio : TenantNotificationMailer::applica($messaggio, $associazione);
    }
}
