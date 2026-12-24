<?php

namespace App\Notifications\Asd;

use App\Models\Convocazione;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Convocazione a una gara, all'atleta o al tutore, con il link per rispondere. */
class ConvocazioneNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const NUOVA = 'nuova';

    public const CAMBIATA = 'cambiata';

    public const ANNULLATA = 'annullata';

    public const PROMEMORIA = 'promemoria';

    /** Porta i testi e non il record, che intanto può cambiare. */
    public string $titolo;

    public string $inizio;

    public ?string $ritrovo;

    public ?string $luogo;

    public ?string $note;

    public string $entro;

    public function __construct(
        public Socio $socio,
        Convocazione $gara,
        public string $squadra,
        public string $esito,
        public ?string $link = null,
        public bool $perTutore = false,
    ) {
        $this->titolo = $gara->titolo;
        $this->inizio = $gara->inizio->format('d/m/Y H:i');
        $this->ritrovo = $gara->ritrovo?->format('d/m/Y H:i');
        $this->luogo = $gara->luogo;
        $this->note = $gara->note;
        $this->entro = $gara->rispondi_entro->format('d/m/Y');
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $nome = $this->socio->nome;
        $gara = "«{$this->titolo}» ({$this->squadra}) del {$this->inizio}";
        [$oggetto, $testo] = match ($this->esito) {
            self::CAMBIATA => ['Convocazione cambiata', "sono cambiati i dati di {$gara}. Serve una nuova risposta."],
            self::ANNULLATA => ['Convocazione annullata', "{$gara} è annullata."],
            self::PROMEMORIA => ['Manca la risposta', "non abbiamo ancora la risposta per {$gara}."],
            default => ['Convocazione', $this->perTutore ? "{$nome} è nei convocati per {$gara}." : "sei tra i convocati per {$gara}."],
        };

        $messaggio = (new MailMessage)
            ->subject($oggetto.': '.$this->titolo.', '.$this->inizio)
            ->greeting($this->perTutore ? 'Ciao,' : "Ciao {$nome},")
            ->line($this->perTutore && $this->esito !== self::NUOVA ? "Per {$nome}: {$testo}" : ucfirst($testo));
        if ($this->esito !== self::ANNULLATA) {
            if ($this->ritrovo !== null) {
                $messaggio->line("Ritrovo: {$this->ritrovo}.");
            }
            if (filled($this->luogo)) {
                $messaggio->line("Luogo: {$this->luogo}.");
            }
            if (filled($this->note)) {
                $messaggio->line($this->note);
            }
            if ($this->link !== null) {
                $messaggio->line("Rispondi entro il {$this->entro}.")->action('Rispondi', $this->link);
            } else {
                $messaggio->line($this->perTutore ? "Rispondi alla segreteria o all'allenatore entro il {$this->entro}." : "La risposta la dà chi ti fa da tutore, entro il {$this->entro}.");
            }
        }

        return TenantNotificationMailer::applica($messaggio->salutation('A presto!'), $this->socio->associazione, $this->perTutore ? null : $this->socio);
    }
}
