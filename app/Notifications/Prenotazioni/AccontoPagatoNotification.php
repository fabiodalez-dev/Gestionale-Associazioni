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
        return $this->baseMail($notifiable, __('Acconto ricevuto — :titolo', $this->dati()))
            ->line(__('abbiamo ricevuto l\'acconto per ":titolo" del :data (prenotazione :codice): i tuoi posti sono riservati.', $this->dati()))
            ->line(__('Resta da pagare il saldo di € :importo entro il :entro. Il biglietto arriva dopo il saldo.', ['importo' => number_format((float) $this->saldo->importo, 2, ',', '.'), 'entro' => $this->saldo->entro?->format('d/m/Y')]))
            ->action(__('Paga il saldo'), $this->urlPagamento())
            ->salutation(__('A presto!'));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_acconto_pagato', 'saldo' => (string) $this->saldo->importo, 'saldo_entro' => $this->saldo->entro?->toDateString()] + $this->datiBase();
    }
}
