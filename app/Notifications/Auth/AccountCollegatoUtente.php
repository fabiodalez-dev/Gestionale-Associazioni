<?php

namespace App\Notifications\Auth;

use App\Models\Utente;
use App\Services\Accesso\SoloSso;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avvisa l'utente che un account esterno (Google, SSO) ora apre il suo accesso:
 * se l'ha collegato qualcun altro, lo viene a sapere. Come il reset della
 * password, parte subito e solo dal mailer di piattaforma.
 */
class AccountCollegatoUtente extends Notification
{
    public function __construct(public string $servizio, public string $email) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        /** @var Utente $notifiable */
        return (new MailMessage)
            ->subject('Account '.$this->servizio.' collegato — '.config('app.name'))
            ->greeting('Ciao '.$notifiable->nome.',')
            ->line('da adesso si può entrare con il tuo utente anche con l\'account '.trim($this->servizio.' '.$this->email).'.')
            ->line('Se l\'hai collegato tu, non devi fare niente.')
            ->line($notifiable->senza_password || SoloSso::attivo()
                ? 'Se non sei stato tu, avvisa subito chi gestisce il gestionale e fatti disattivare l\'utente.'
                : 'Se non sei stato tu, scollegalo dal tuo profilo e cambia subito la password: cambiarla e basta non toglie il collegamento.')
            ->action('Vai al profilo', rtrim((string) config('app.url'), '/').route('profile.show', [], false))
            ->salutation('A presto!');
    }
}
