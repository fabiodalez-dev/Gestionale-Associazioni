<?php

namespace App\Notifications\Auth;

use App\Models\Utente;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Qualcuno ha tolto la verifica in due passaggi alla persona: se non l'ha
 * chiesto, deve saperlo subito. Parte dal solo mailer di piattaforma, come il
 * recupero della password.
 */
class DoppioFattoreAzzeratoNotification extends Notification
{
    /** @param  string|null  $chi  null da riga di comando */
    public function __construct(public ?string $chi) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        /** @var Utente $notifiable */
        return (new MailMessage)
            ->subject('Doppio fattore azzerato — '.config('app.name'))
            ->greeting('Ciao '.$notifiable->nome.',')
            ->line(($this->chi ?? 'chi gestisce il server').' ha azzerato la verifica in due passaggi del tuo utente. Sei fuori da tutti i dispositivi, e i tuoi token API personali e l\'indirizzo del calendario non valgono più.')
            ->line('Entra di nuovo e riattivala subito dal tuo profilo. Salva i codici di recupero: servono se perdi il telefono.')
            ->line('Se non l\'hai chiesto tu, avvisa subito chi gestisce il gestionale: qualcuno potrebbe provare a entrare al posto tuo.')
            ->action('Vai al profilo', rtrim((string) config('app.url'), '/').route('profile.show', [], false))
            ->salutation('A presto!');
    }
}
