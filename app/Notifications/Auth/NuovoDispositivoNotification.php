<?php

namespace App\Notifications\Auth;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Accesso allo staff da un dispositivo mai visto. Solo alla persona: contiene
 * il suo IP. Come il recupero password usa sempre l'SMTP di sistema.
 */
class NuovoDispositivoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $dispositivo, public string $ip, public string $quando) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Accesso da un nuovo dispositivo — '.config('app.name'))
            ->greeting('Ciao!')
            ->line("Il {$this->quando} qualcuno è entrato nel gestionale con il tuo account da un dispositivo che non conosciamo: {$this->dispositivo}, indirizzo IP {$this->ip}.")
            ->line('Se sei stato tu non devi fare niente. Capita anche se hai cancellato i cookie del browser.')
            ->line('Se non sei stato tu, cambia subito la password dal tuo profilo: tutti gli altri accessi si chiudono da soli.')
            ->action('Controlla dove sei connesso', route('profile.show').'#dispositivi')
            ->salutation('— '.config('app.name'));
    }
}
