<?php

namespace App\Notifications\Auth;

use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** L'obbligo del doppio fattore comincia a riguardare la persona: entro quando attivarlo. */
class DoppioFattoreRichiestoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $entro) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        /** @var Utente $notifiable */
        $messaggio = (new MailMessage)
            ->subject("Attiva il doppio fattore entro il {$this->entro}")
            ->greeting('Ciao!')
            ->line('La tua associazione chiede il doppio fattore a chi ha il tuo ruolo nel gestionale: oltre alla password, un codice che cambia ogni 30 secondi, letto da un\'app sul telefono.')
            ->line("Attivalo dal tuo profilo entro il {$this->entro}. Dopo quel giorno potrai entrare, ma vedrai solo la pagina per attivarlo.")
            ->line('Quando lo attivi salva i codici di recupero: servono se perdi il telefono.')
            ->action('Vai al tuo profilo', route('profile.show'))
            ->salutation('— '.config('app.name'));

        return TenantNotificationMailer::applica($messaggio, $notifiable->associazione);
    }
}
