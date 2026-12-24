<?php

namespace App\Notifications\Prenotazioni;

use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use Illuminate\Notifications\Messages\MailMessage;

/** Acconto ricevuto: i posti sono riservati, il biglietto arriva con il saldo. */
class AccontoPagatoNotification extends PrenotazioneNotification
{
    public function __construct(Prenotazione $prenotazione, public PagamentoPrenotazione $saldo)
    {
        parent::__construct($prenotazione);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->baseMail($notifiable, 'Acconto ricevuto — '.$this->titoloEvento())
            ->line('abbiamo ricevuto l\'acconto per "'.$this->titoloEvento().'" del '.$this->dataEvento().' (prenotazione '.$this->prenotazione->codice.'): i tuoi posti sono riservati.')
            ->line('Resta da pagare il saldo di € '.number_format((float) $this->saldo->importo, 2, ',', '.').' entro il '.$this->saldo->entro?->format('d/m/Y').'. Il biglietto arriva dopo il saldo.')
            ->action('Paga il saldo', $this->urlPagamento())
            ->salutation('A presto!');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_acconto_pagato', 'saldo' => (string) $this->saldo->importo, 'saldo_entro' => $this->saldo->entro?->toDateString()] + $this->datiBase();
    }
}
