<?php

namespace App\Notifications\Prenotazioni;

use Illuminate\Notifications\Messages\MailMessage;

/** Il denaro è arrivato quando la prenotazione era scaduta e i posti non c'erano più. */
class PagamentoInRitardoNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        return $this->baseMail($notifiable, __('Pagamento arrivato in ritardo — :titolo', $this->dati()))
            ->line(__('il pagamento della prenotazione :codice per ":titolo" del :data è arrivato quando era già scaduta, e non è stato possibile confermarla.', $this->dati()))
            ->line(__('Non devi fare nulla: l\'associazione ha ricevuto il pagamento e ti contatterà per restituirtelo o trovare un\'altra soluzione.'))
            ->salutation(__('A presto!'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_pagamento_in_ritardo'] + $this->datiBase();
    }
}
