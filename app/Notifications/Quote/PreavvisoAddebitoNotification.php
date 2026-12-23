<?php

namespace App\Notifications\Quote;

use App\Models\AddebitoSepa;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Preavviso dell'addebito SEPA: importo, data, mandato e creditore, come
 * chiedono le regole dello schema prima di ogni addebito.
 */
class PreavvisoAddebitoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public AddebitoSepa $addebito) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $associazione = $this->addebito->associazione;
        $mandato = $this->addebito->mandato;
        $importo = number_format((float) $this->addebito->importo, 2, ',', '.');

        $messaggio = (new MailMessage)
            ->subject('Addebito in arrivo sul tuo conto')
            ->greeting('Ciao '.$mandato?->intestatario.',')
            ->line("il {$this->addebito->distinta?->addebito_il->format('d/m/Y')} addebiteremo € {$importo} sul conto {$mandato?->ibanMascherato()}.")
            ->line('Causale: '.$this->addebito->descrizione)
            ->line("Mandato {$mandato?->riferimento}, creditore {$associazione?->sepa()->creditore}.")
            ->line('Se qualcosa non torna, scrivici prima di quella data.');

        return TenantNotificationMailer::applica($messaggio, $associazione);
    }
}
