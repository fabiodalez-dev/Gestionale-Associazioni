<?php

namespace App\Notifications\Operativita;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email con i numeri della settimana, per chi l'ha accesa dal profilo. */
class RiepilogoSettimanaleNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param list<array{titolo: string, testo: string, url: string}> $righe */
    public function __construct(
        public readonly Associazione $associazione,
        public readonly array $righe,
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
        $messaggio = TenantNotificationMailer::applica((new MailMessage)
            ->subject('La settimana di '.$this->associazione->nome)
            ->greeting('Ciao '.($notifiable->nome ?? '').',')
            ->line('ecco i numeri della settimana di '.$this->associazione->nome.'.')
            ->action('Apri il gestionale', route('dashboard'))
            ->line('Ricevi questa email perché l\'hai accesa tu: giorno e spegnimento sono nel tuo profilo, '.route('profile.show').'.'), $this->associazione);
        $messaggio->viewData['righe'] = $this->righe;

        return $messaggio;
    }
}
