<?php

namespace App\Notifications\Prenotazioni;

use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use Illuminate\Notifications\Messages\MailMessage;

/** Promemoria del saldo: una volta prima della data e una dopo, se è passata. */
class SaldoDaPagareNotification extends PrenotazioneNotification
{
    public function __construct(Prenotazione $prenotazione, public PagamentoPrenotazione $saldo)
    {
        parent::__construct($prenotazione);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $scaduto = $this->saldo->inRitardo();
        $entro = ['entro' => $this->saldo->entro?->format('d/m/Y')];

        return $this->baseMail($notifiable, $scaduto ? __('Saldo scaduto — :titolo', $this->dati()) : __('Saldo da pagare — :titolo', $this->dati()))
            ->line(__('per ":titolo" del :data (prenotazione :codice) resta da pagare il saldo di € :importo.', $this->dati(['importo' => number_format((float) $this->saldo->importo, 2, ',', '.')])))
            ->line($scaduto ? __('Andava pagato entro il :entro. Se non puoi più partecipare avvisa l\'associazione.', $entro) : __('Va pagato entro il :entro.', $entro))
            ->action(__('Paga il saldo'), $this->urlPagamento())
            ->salutation(__('A presto!'));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_saldo_da_pagare', 'saldo' => (string) $this->saldo->importo, 'saldo_entro' => $this->saldo->entro?->toDateString()] + $this->datiBase();
    }
}
