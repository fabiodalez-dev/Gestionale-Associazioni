<?php

namespace App\Notifications\Prenotazioni;

use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Prenotazione annullata (dall'utente o dall'amministrazione):
 * conferma con il motivo registrato.
 */
class AnnullataNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $message = $this->baseMail($notifiable, 'Prenotazione annullata — '.$this->titoloEvento())
            ->line('la prenotazione '.$this->prenotazione->codice
                .' per "'.$this->titoloEvento().'" del '.$this->dataEvento()
                .' è stata annullata.');

        if (filled($this->prenotazione->motivo_annullamento)) {
            $message->line('Motivo: '.$this->prenotazione->motivo_annullamento.'.');
        }

        // Annullo o rinuncia per colpa dell'evento: ciò che è versato va restituito tutto
        $evento = $this->evento();
        if ($this->prenotazione->versato() > 0 && ($evento?->isAnnullato() || $this->prenotazione->rinvio_risposta === Prenotazione::RINVIO_RINUNCIA)) {
            $message->line('L\'associazione ti restituirà ciò che hai pagato: € '.number_format($this->prenotazione->versato(), 2, ',', '.').'. Non devi fare nulla.');
        } elseif ($this->prenotazione->versato() > 0) {
            $nonRimborsabile = $this->prenotazione->pagamenti->contains(fn (PagamentoPrenotazione $p) => $p->tipo === PagamentoPrenotazione::ACCONTO && $p->pagato_at !== null && ! $p->rimborsabile);
            $message->line($nonRimborsabile
                ? 'Se hai annullato tu, l\'acconto non è rimborsabile. Per ogni altro rimborso verrai contattato dall\'associazione.'
                : 'Per l\'eventuale rimborso verrai contattato dall\'associazione.');
        }

        if ($evento === null || $evento->trashed() || $evento->isAnnullato()) {
            return $message->salutation('A presto!');
        }

        return $message
            ->line('Puoi sempre prenotare di nuovo dal sito, posti permettendo.')
            ->salutation('A presto!');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_annullata'] + $this->datiBase() + [
            'annullata_at' => $this->prenotazione->annullata_at?->toIso8601String(),
            'motivo_annullamento' => $this->prenotazione->motivo_annullamento,
        ];
    }
}
