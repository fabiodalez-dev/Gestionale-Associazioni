<?php

namespace App\Notifications\Prenotazioni;

use App\Support\OraItaliana;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Promemoria del giorno prima (scheduler prenotazioni:promemoria-eventi):
 * inviato alle prenotazioni confermate di eventi che iniziano tra 24 e
 * 48 ore, se la preferenza "promemoria eventi" dell'account è attiva.
 */
class PromemoriaEventoNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $evento = $this->evento();

        $message = $this->baseMail($notifiable, __('Promemoria: :titolo è domani!', $this->dati()))
            ->line(__('ti ricordiamo la tua prenotazione :codice per ":titolo" del :data.', $this->dati()))
            ->line(__('Posti prenotati: :posti.', $this->dati()));

        if (filled($evento?->luogo)) {
            $message->line(__('Luogo: :luogo.', ['luogo' => $evento->luogo]));
        }

        $equipaggiamento = $evento?->schedaUscita()['equipaggiamento'] ?? null;
        if ($equipaggiamento !== null) {
            // Una riga per volta: line() toglierebbe gli a capo di un elenco
            $righe = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $equipaggiamento) ?: []), filled(...)));
            $message->line(__('Equipaggiamento: :equipaggiamento', ['equipaggiamento' => array_shift($righe)]))->lines($righe);
        }

        return $message
            ->action(__('Vedi il biglietto'), $this->urlDettaglio())
            ->line(__('Presenta il QR code del biglietto all\'ingresso per il check-in.'))
            ->salutation(__('A presto!'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $evento = $this->evento();

        return ['tipo' => 'prenotazione_promemoria_evento'] + $this->datiBase() + [
            'data_evento' => $evento === null ? null : OraItaliana::istante($evento->data_evento)->toIso8601String(),
        ];
    }
}
