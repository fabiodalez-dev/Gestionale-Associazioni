<?php

namespace App\Notifications\Adempimenti;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A chi gestisce il protocollo: le registrazioni a cui rispondere entro pochi giorni. Solo numero e data. */
class TerminiProtocolloNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  non-empty-list<array{numero: string, data: string}>  $termini */
    public function __construct(public Associazione $associazione, public array $termini) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $totale = count($this->termini);
        $messaggio = (new MailMessage)
            ->subject($totale === 1 ? "Protocollo {$this->termini[0]['numero']}: rispondere entro il {$this->termini[0]['data']}" : "Protocollo: {$totale} risposte da dare entro pochi giorni")
            ->greeting('Ciao!')
            ->line($totale === 1 ? 'C\'è una registrazione del protocollo che aspetta una risposta:' : 'Ci sono registrazioni del protocollo che aspettano una risposta:');
        foreach ($this->termini as $termine) {
            $messaggio->line("- {$termine['numero']}: entro il {$termine['data']}");
        }
        $messaggio->action('Apri i termini aperti', route('protocollo.index', ['termini' => 1]))->salutation('— '.config('app.name'));

        return TenantNotificationMailer::applica($messaggio, $this->associazione);
    }
}
