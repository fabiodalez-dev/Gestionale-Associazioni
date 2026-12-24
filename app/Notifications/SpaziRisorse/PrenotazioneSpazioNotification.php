<?php

namespace App\Notifications\SpaziRisorse;

use App\Models\PrenotazioneSpazio;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Passaggi della prenotazione di uno spazio fatta da un socio. Porta i testi
 * e non il record, che intanto può cambiare.
 */
class PrenotazioneSpazioNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const ESITO_RIFIUTATA = 'rifiutata';

    /** Liberata perché non pagata in tempo. */
    public const ESITO_LIBERATA = 'liberata';

    public const ESITO_SPOSTATA = 'spostata';

    public const ESITO_PROMEMORIA = 'promemoria';

    public function __construct(
        public Socio $socio,
        public string $spazio,
        public string $quando,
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
        $cosa = "«{$this->spazio}», {$this->quando}";
        [$oggetto, $testo] = match ($this->esito) {
            PrenotazioneSpazio::STATO_IN_APPROVAZIONE => ['Richiesta ricevuta', "abbiamo ricevuto la tua richiesta per {$cosa}. L'orario è tenuto da parte: ti scriviamo appena l'associazione risponde."],
            PrenotazioneSpazio::STATO_ANNULLATA => ['Prenotazione annullata', "la prenotazione di {$cosa} è annullata. Se avevi già pagato, per il rimborso scrivi alla segreteria."],
            self::ESITO_RIFIUTATA => ['Richiesta non accolta', "la richiesta per {$cosa} non è stata accolta. Per informazioni scrivi alla segreteria."],
            self::ESITO_LIBERATA => ['Orario liberato', "il pagamento per {$cosa} non è arrivato in tempo, quindi l'orario è tornato libero. Se c'è ancora posto puoi prenotare di nuovo."],
            self::ESITO_SPOSTATA => ['Prenotazione spostata', "la segreteria ha cambiato la tua prenotazione. Ora è: {$cosa}."],
            self::ESITO_PROMEMORIA => ['Promemoria', "ti ricordiamo la prenotazione di {$cosa}."],
            default => ['Prenotazione confermata', "la prenotazione di {$cosa} è confermata."],
        };

        $messaggio = (new MailMessage)
            ->subject($oggetto.': '.$this->spazio.' — '.($associazione->nome ?? 'Associazione'))
            ->greeting('Ciao '.$this->socio->nome.',')
            ->line($testo);
        if ($this->pagaEntro !== null) {
            $messaggio->line("Per tenere l'orario paga entro il {$this->pagaEntro}. Trovi la quota nella tua area riservata.");
        }

        return TenantNotificationMailer::applica($messaggio->salutation('A presto!'), $associazione, $this->socio);
    }
}
