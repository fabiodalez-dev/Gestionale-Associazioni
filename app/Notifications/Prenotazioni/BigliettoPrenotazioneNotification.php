<?php

namespace App\Notifications\Prenotazioni;

use App\Models\Prenotazione;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Prenotazioni\BigliettoService;
use App\Services\Prenotazioni\DestinatarioPrenotazione;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Reinvio del biglietto di una prenotazione confermata (azione admin
 * "reinvia biglietto", best-effort: invio sincrono, eccezioni gestite
 * dal chiamante). Email per tenant (TenantNotificationMailer) con il
 * PDF del biglietto in allegato.
 */
class BigliettoPrenotazioneNotification extends Notification
{
    public function __construct(public Prenotazione $prenotazione) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $associazione = $this->prenotazione->associazione;
        $evento = $this->prenotazione->evento()->withoutGlobalScope('associazione')->first();

        /** @var BigliettoService $biglietti */
        $biglietti = app(BigliettoService::class);

        $titolo = $evento->titolo ?? __('Evento');
        $data = $evento?->data_evento?->format('d/m/Y H:i');

        $message = (new MailMessage)
            ->subject(__('Il tuo biglietto — :titolo', ['titolo' => $titolo]))
            ->greeting(__('Ciao :nome,', ['nome' => $notifiable->nome ?? DestinatarioPrenotazione::socio($this->prenotazione)?->nome]))
            ->line($data === null
                ? __('in allegato trovi il biglietto della tua prenotazione :codice per ":titolo".', ['codice' => $this->prenotazione->codice, 'titolo' => $titolo])
                : __('in allegato trovi il biglietto della tua prenotazione :codice per ":titolo" del :data.', ['codice' => $this->prenotazione->codice, 'titolo' => $titolo, 'data' => $data]))
            ->line(__('Posti prenotati: :posti.', ['posti' => $this->prenotazione->posti]))
            ->line(__('Presenta il QR code del biglietto all\'ingresso per il check-in.'))
            ->salutation(__('A presto!'))
            ->attachData(
                $biglietti->pdfBinary($this->prenotazione),
                $biglietti->pdfFilename($this->prenotazione),
                ['mime' => 'application/pdf']
            );

        return TenantNotificationMailer::applica($message, $associazione);
    }
}
