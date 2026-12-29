<?php

namespace App\Notifications\Prenotazioni;

use App\Models\PagamentoPrenotazione;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Prenotazione creata in attesa di pagamento: posti riservati per
 * 30 minuti, link alla pagina di pagamento (scelta gateway + countdown).
 */
class InAttesaPagamentoNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $importo = number_format($this->prenotazione->importoDovuto(), 2, ',', '.');
        $saldo = $this->prenotazione->pagamenti->last();
        $scadenza = $this->prenotazione->scadenza_pagamento_at;

        $message = $this->baseMail($notifiable, __('Completa il pagamento — :titolo', $this->dati()))
            ->line((int) $this->prenotazione->posti === 1
                ? __('abbiamo riservato 1 posto per ":titolo" del :data (prenotazione :codice).', $this->dati())
                : __('abbiamo riservato :posti posti per ":titolo" del :data (prenotazione :codice).', $this->dati()))
            ->line($saldo?->tipo === PagamentoPrenotazione::SALDO
                ? __('Importo da pagare: € :importo, come acconto. Il saldo di € :saldo va pagato entro il :entro.', ['importo' => $importo, 'saldo' => number_format((float) $saldo->importo, 2, ',', '.'), 'entro' => $saldo->entro?->format('d/m/Y')])
                : __('Importo da pagare: € :importo.', ['importo' => $importo]))
            ->action(__('Paga ora'), $this->urlPagamento());

        if ($scadenza !== null) {
            $message->line(__('I posti restano riservati fino alle :ora del :giorno: dopo, la prenotazione scade e i posti vengono liberati.', ['ora' => $scadenza->format('H:i'), 'giorno' => $scadenza->format('d/m/Y')]));
        }

        return $message->salutation(__('A presto!'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_in_attesa_pagamento'] + $this->datiBase() + [
            'importo_totale' => (string) $this->prenotazione->importo_totale,
            'scadenza_pagamento_at' => $this->prenotazione->scadenza_pagamento_at?->toIso8601String(),
        ];
    }
}
