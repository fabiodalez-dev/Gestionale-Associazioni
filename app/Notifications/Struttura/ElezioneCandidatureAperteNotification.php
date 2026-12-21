<?php

namespace App\Notifications\Struttura;

use App\Models\Elezione;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Ai soci con diritto di voto (issue #9): si sono aperte le candidature per
 * l'elezione di un organo sociale, con periodo, posti e link all'area soci
 * dove candidarsi.
 */
class ElezioneCandidatureAperteNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Elezione $elezione) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $associazione = $this->elezione->associazione;
        $nomeAssociazione = $associazione->nome ?? 'la tua associazione';
        $organo = $this->elezione->organoLabel();
        $assemblea = $this->elezione->riunione?->data_ora?->format('d/m/Y');
        $posti = $this->elezione->posti === 1 ? '1 posto' : "{$this->elezione->posti} posti";

        $message = (new MailMessage)
            ->subject("Elezione {$organo}: candidature aperte")
            ->greeting(trim('Ciao '.($notifiable->nome ?? '')))
            ->line("All'assemblea del {$assemblea} si elegge {$organo} di {$nomeAssociazione}: {$posti}.")
            ->line("Le candidature sono aperte dal {$this->elezione->candidature_dal->format('d/m/Y')} al {$this->elezione->candidature_al->format('d/m/Y')}.");

        if ($this->elezione->anzianita_minima_mesi > 0) {
            $message->line("Per candidarsi servono almeno {$this->elezione->anzianita_minima_mesi} mesi di iscrizione.");
        }

        $message
            ->line('Puoi candidarti dall\'area soci, presentandoti in poche righe.')
            ->action('Vai all\'area soci', route('area-soci.assemblee'))
            ->salutation("A presto, {$nomeAssociazione}");

        return TenantNotificationMailer::applica($message, $associazione, $notifiable instanceof Socio ? $notifiable : null);
    }
}
