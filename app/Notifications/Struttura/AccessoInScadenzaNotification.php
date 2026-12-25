<?php

namespace App\Notifications\Struttura;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Agli amministratori, una settimana prima che finisca l'accesso di una persona dello staff. */
class AccessoInScadenzaNotification extends Notification
{
    public function __construct(public Associazione $associazione, public string $chi, public string $giorno) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return TenantNotificationMailer::applica((new MailMessage)
            ->greeting('Ciao!')
            ->subject('Sta per finire l\'accesso di '.$this->chi)
            ->line($this->chi.' può entrare nel gestionale di '.$this->associazione->nome.' fino al '.$this->giorno.' compreso.')
            ->line('Dopo l\'accesso si spegne da solo. Se serve ancora, sposta la data; altrimenti non devi fare niente.')
            ->action('Vai a Ruoli e permessi', route('ruoli.index'))
            ->salutation('— '.config('app.name')), $this->associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'accesso_in_scadenza', 'associazione_id' => $this->associazione->id, 'chi' => $this->chi, 'giorno' => $this->giorno];
    }
}
