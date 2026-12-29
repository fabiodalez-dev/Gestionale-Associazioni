<?php

namespace App\Notifications\Prenotazioni;

use App\Http\Controllers\FrontendPubblico\RinvioPubblicoController;
use App\Models\Evento;
use App\Support\OraItaliana;
use Illuminate\Notifications\Messages\MailMessage;

/** Evento spostato: la nuova data e il link personale per confermare o rinunciare. */
class EventoRinviatoNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $evento = $this->evento();
        $messaggio = $this->baseMail($notifiable, __('Nuova data — :titolo', $this->dati()))
            ->line(__('":titolo", che hai prenotato con il codice :codice, è stato rinviato.', $this->dati()))
            ->line(__('Data di prima: :data.', ['data' => $evento?->rinviato_dal?->format('d/m/Y H:i') ?? '—']))
            ->line(__('Nuova data: :data.', $this->dati()));
        if (filled($evento?->avviso_cambio)) {
            $messaggio->line($evento->avviso_cambio);
        }
        // Un secondo rinvio, o l'annullo, possono arrivare prima dell'invio
        if ($evento === null || ! $evento->rinvioAperto()) {
            return $messaggio->salutation(__('A presto!'));
        }

        return $messaggio
            ->line(__('Facci sapere entro il :data se puoi venire. Se non rispondi la prenotazione resta valida per la nuova data.', ['data' => $evento->rinvio_entro?->format('d/m/Y')]))
            ->action(__('Conferma o rinuncia'), RinvioPubblicoController::url($this->prenotazione, $evento))
            ->line(__('Se rinunci, ciò che hai già pagato ti verrà restituito dall\'associazione.'))
            ->line(__('Il link è personale: chi lo apre può rispondere al posto tuo.'))
            ->salutation(__('A presto!'));
    }

    /** Nell'anteprima delle email l'evento di esempio non è nel database. */
    protected function evento(): ?Evento
    {
        $caricato = $this->prenotazione->relationLoaded('evento') ? $this->prenotazione->evento : null;

        return parent::evento() ?? $caricato;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $evento = $this->evento();

        return ['tipo' => 'prenotazione_evento_rinviato', 'nuova_data' => $evento === null ? null : OraItaliana::istante($evento->data_evento)->toIso8601String(), 'rispondi_entro' => $evento?->rinvio_entro?->toDateString()] + $this->datiBase();
    }
}
