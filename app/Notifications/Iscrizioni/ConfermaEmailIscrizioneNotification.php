<?php

namespace App\Notifications\Iscrizioni;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Moduli\DocumentiModulo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Link firmato per confermare l'email di chi chiede l'iscrizione da ospite
 * (senza account) dal modulo pubblico /a/{slug}/iscriviti. Solo dopo il
 * clic la richiesta arriva all'associazione.
 */
class ConfermaEmailIscrizioneNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Associazione $associazione,
        public string $url,
        public string $nome,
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
        $nomeAssociazione = $this->associazione->nome ?? 'Associazione';

        $message = (new MailMessage)
            // Oggetto fisso: nessun testo scritto nel modulo pubblico
            ->subject(__('Conferma la tua richiesta di iscrizione — :associazione', ['associazione' => $nomeAssociazione]))
            ->greeting($this->nome !== '' ? __('Ciao :nome,', ['nome' => $this->nome]) : __('Ciao,'))
            ->line(__('per inviare la tua richiesta di iscrizione a ":associazione" conferma che questo indirizzo email è tuo.', ['associazione' => $nomeAssociazione]))
            ->action(__('Conferma la richiesta'), $this->url)
            ->line(__('Il link vale :ore ore: senza conferma la richiesta non viene inviata.', ['ore' => FormIscrizioneService::ORE_VALIDITA_CONFERMA]))
            ->line(__('Se non hai chiesto tu l\'iscrizione, ignora questa email: non succede nulla.'))
            ->salutation(__('A presto!'));

        // Solo i link: l'indirizzo non è ancora confermato, i PDF arrivano dopo il clic
        app(DocumentiModulo::class)->nellEmail($message, $this->associazione, allega: false);

        return TenantNotificationMailer::applica($message, $this->associazione);
    }
}
