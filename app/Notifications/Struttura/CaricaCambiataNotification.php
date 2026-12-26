<?php

namespace App\Notifications\Struttura;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use App\Support\TestoMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Al presidente: nuovo amministratore, o ruoli di una persona dello staff cambiati. */
class CaricaCambiataNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Associazione $associazione,
        public string $persona,
        public string $prima,
        public string $dopo,
        public string $autore,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $persona = TestoMarkdown::neutralizza($this->persona);
        $autore = TestoMarkdown::neutralizza($this->autore);

        $messaggio = (new MailMessage)
            ->subject('Cambio negli accessi al gestionale: '.$this->persona)
            ->greeting('Ciao!')
            ->line($this->prima === ''
                ? "{$autore} ha dato a {$persona} l'accesso al gestionale con questo ruolo: {$this->dopo}."
                : "{$autore} ha cambiato i ruoli di {$persona} nel gestionale. Prima: {$this->prima}. Ora: {$this->dopo}.")
            ->line('Se non te l\'aspettavi parlane subito con chi l\'ha fatto.')
            ->action('Vedi ruoli e permessi', route('ruoli.index'))
            ->salutation('— '.config('app.name'));

        return TenantNotificationMailer::applica($messaggio, $this->associazione);
    }
}
