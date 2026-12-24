<?php

namespace App\Notifications\VolontariTurni;

use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Alla persona: un'abilitazione sta per scadere. */
class AbilitazioneInScadenzaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Associazione $associazione,
        public string $nome,
        public string $tipo,
        public string $scade,
        public ?Socio $socio = null,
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
            ->subject("{$this->tipo}: scade il {$this->scade}")
            ->greeting("Ciao {$this->nome},")
            ->line("la tua abilitazione «{$this->tipo}» scade il {$this->scade}.")
            ->line('Quando la rinnovi porta o manda il nuovo attestato alla segreteria.')
            ->salutation('A presto!'), $this->associazione, $this->socio);
    }
}
