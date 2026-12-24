<?php

namespace App\Notifications\Asd;

use App\Models\IscrizioneCorso;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Esito di un'iscrizione al corso fatta online: ricevuta, confermata, in
 * lista d'attesa, non accolta, posto liberato. Per un minorenne va al tutore.
 * Porta i testi e non il record: il posto liberato cancella l'iscrizione.
 */
class IscrizioneCorsoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Il posto si è liberato perché la prima quota non è stata pagata. */
    public const ESITO_LIBERATO = 'liberato';

    public function __construct(
        public Socio $socio,
        public string $corso,
        public string $esito,
        public ?string $pagaEntro = null,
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
        $associazione = $this->socio->associazione;
        $chi = $this->socio->isMinorenne() ? 'di '.$this->socio->nome.' ' : '';
        [$oggetto, $testo] = match ($this->esito) {
            IscrizioneCorso::STATO_IN_APPROVAZIONE => ['Richiesta ricevuta', "abbiamo ricevuto la richiesta di iscrizione {$chi}al corso «{$this->corso}». Ti scriviamo appena l'associazione la valuta."],
            IscrizioneCorso::STATO_LISTA_ATTESA => ['Lista d\'attesa', "il corso «{$this->corso}» è al completo: l'iscrizione {$chi}è in lista d'attesa. Se si libera un posto ti avvisiamo."],
            IscrizioneCorso::STATO_RITIRATA => ['Iscrizione non accolta', "l'iscrizione {$chi}al corso «{$this->corso}» non è stata accolta. Per informazioni scrivi alla segreteria."],
            self::ESITO_LIBERATO => ['Posto liberato', "la prima quota del corso «{$this->corso}» non risulta pagata in tempo, quindi abbiamo liberato il posto. Se il corso è ancora aperto puoi iscriverti di nuovo."],
            default => ['Iscrizione confermata', "l'iscrizione {$chi}al corso «{$this->corso}» è confermata."],
        };

        $messaggio = (new MailMessage)
            ->subject($oggetto.': '.$this->corso.' — '.($associazione->nome ?? 'Associazione'))
            ->greeting('Ciao,')
            ->line($testo);
        if ($this->pagaEntro !== null) {
            $messaggio->line("Per tenere il posto paga la prima quota entro il {$this->pagaEntro}. La trovi nella tua area riservata, tra le quote.");
        }

        return TenantNotificationMailer::applica($messaggio->salutation('A presto!'), $associazione, $this->socio);
    }
}
