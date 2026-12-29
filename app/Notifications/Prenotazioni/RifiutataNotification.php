<?php

namespace App\Notifications\Prenotazioni;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Richiesta di prenotazione rifiutata dall'amministrazione (evento con
 * richiede_approvazione): la prenotazione passa ad annullata, il motivo
 * inserito dall'admin viene riportato all'account e i posti rilasciati
 * promuovono la lista d'attesa.
 */
class RifiutataNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $message = $this->baseMail($notifiable, __('Richiesta di prenotazione non approvata — :titolo', $this->dati()))
            ->line(__('la tua richiesta di prenotazione :codice per ":titolo" del :data non è stata approvata dall\'associazione.', $this->dati()));

        if (filled($this->prenotazione->motivo_rifiuto)) {
            $message->line(__('Motivo: :motivo.', ['motivo' => $this->prenotazione->motivo_rifiuto]));
        }

        return $message
            ->line(__('Per qualsiasi chiarimento puoi contattare direttamente l\'associazione.'))
            ->salutation(__('A presto!'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_rifiutata'] + $this->datiBase() + [
            'motivo_rifiuto' => $this->prenotazione->motivo_rifiuto,
        ];
    }
}
