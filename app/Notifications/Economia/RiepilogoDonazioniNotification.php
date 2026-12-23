<?php

namespace App\Notifications\Economia;

use App\Models\Associazione;
use App\Services\Economia\RiepilogoDonazioni;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Riepilogo annuale delle donazioni, con l'attestazione in PDF allegata.
 */
class RiepilogoDonazioniNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Associazione $associazione, public int $anno, public string $donazioneId) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $riepilogo = app(RiepilogoDonazioni::class);
        $donatore = $riepilogo->donatore($this->associazione->id, $this->anno, $this->donazioneId);

        $messaggio = (new MailMessage)
            ->subject("Le tue donazioni del {$this->anno}")
            ->greeting('Ciao '.($donatore['nome'] ?? '').',')
            ->line("in allegato trovi il riepilogo delle donazioni che hai fatto a {$this->associazione->nome} nel {$this->anno}.")
            ->line('Conservalo con la dichiarazione dei redditi, insieme alla prova del pagamento.')
            ->salutation('Grazie!');
        if ($donatore !== null) {
            $messaggio->attachData($riepilogo->pdf($this->associazione, $this->anno, $donatore), "donazioni-{$this->anno}.pdf", ['mime' => 'application/pdf']);
        }

        return TenantNotificationMailer::applica($messaggio, $this->associazione);
    }
}
