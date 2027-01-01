<?php

namespace App\Notifications\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use App\Support\OraItaliana;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Promemoria del certificato medico in scadenza o scaduto (modalità
 * ASD/SSD, issue #83), inviato da PromemoriaCertificatiService al socio
 * (solo email) o, per un minorenne, al tutore (destinatario anonimo).
 * Il testo segue la data di scadenza al momento dell'invio.
 */
class CertificatoMedicoInScadenzaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Socio $socio,
        public readonly DocumentoSocio $documento,
        public readonly bool $perTutore = false,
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
        $associazione = Associazione::query()->find($this->socio->associazione_id);
        $nomeAssociazione = $associazione->nome ?? 'la tua associazione';
        $scadenza = $this->documento->data_scadenza;
        $data = $scadenza?->format('d/m/Y') ?? '';
        $scaduto = $scadenza !== null && $scadenza->copy()->startOfDay()->lt(OraItaliana::giorno());
        $giorni = $scadenza !== null ? (int) OraItaliana::giorno()->diffInDays($scadenza->copy()->startOfDay(), false) : 0;

        $soggetto = $this->perTutore ? "Il certificato medico di {$this->socio->nome_completo}" : 'Il tuo certificato medico';
        $frase = $scaduto
            ? "{$soggetto} è scaduto il {$data}."
            : "{$soggetto} scade il {$data}".($giorni > 0 ? " (tra {$giorni} ".($giorni === 1 ? 'giorno' : 'giorni').').' : '.');

        $message = (new MailMessage)
            ->subject($scaduto
                ? "Certificato medico scaduto — {$nomeAssociazione}"
                : "Certificato medico in scadenza il {$data} — {$nomeAssociazione}")
            ->greeting($this->perTutore ? 'Buongiorno,' : 'Ciao '.$this->socio->nome.',')
            ->line($frase)
            ->line($this->perTutore
                ? 'Ti scriviamo perché sei indicato come tutore. Senza un certificato valido potrebbe non essere possibile partecipare agli allenamenti e alle attività sportive.'
                : 'Senza un certificato valido potrebbe non essere possibile partecipare agli allenamenti e alle attività sportive.')
            ->line('Consegna il nuovo certificato alla segreteria appena possibile. Se lo hai già fatto, ignora questa email.')
            ->salutation("Grazie da {$nomeAssociazione}!");

        return TenantNotificationMailer::applica($message, $associazione, $this->socio);
    }
}
