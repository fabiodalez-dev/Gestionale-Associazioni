<?php

namespace App\Notifications\Prenotazioni;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Finestra di pagamento superata: la prenotazione è scaduta e i posti
 * sono stati liberati (eventuale promozione della lista d'attesa).
 */
class PagamentoScadutoNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        return $this->baseMail($notifiable, __('Prenotazione scaduta — :titolo', $this->dati()))
            ->line(__('il pagamento della prenotazione :codice per ":titolo" del :data non è arrivato in tempo: la prenotazione è scaduta e i posti sono stati liberati.', $this->dati()))
            ->line(__('Se sei ancora interessato puoi prenotare di nuovo dal sito (posti permettendo).'))
            ->salutation(__('A presto!'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_pagamento_scaduto'] + $this->datiBase();
    }
}
