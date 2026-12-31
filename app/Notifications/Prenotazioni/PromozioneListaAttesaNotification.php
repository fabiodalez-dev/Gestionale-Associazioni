<?php

namespace App\Notifications\Prenotazioni;

use App\Models\Prenotazione;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Promozione dalla lista d'attesa (si sono liberati posti):
 * - evento gratuito → prenotazione già confermata;
 * - evento a pagamento → in attesa di pagamento con finestra dedicata
 *   di 24h e link alla pagina di pagamento.
 */
class PromozioneListaAttesaNotification extends PrenotazioneNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $message = $this->baseMail($notifiable, __('Posti liberati: sei stato promosso! — :titolo', $this->dati()))
            ->line(__('buone notizie: si sono liberati posti per ":titolo" del :data e la tua prenotazione :codice è stata promossa dalla lista d\'attesa.', $this->dati()));

        if ($this->prenotazione->stato === Prenotazione::STATO_IN_ATTESA_PAGAMENTO) {
            $importo = number_format($this->prenotazione->importoDovuto(), 2, ',', '.');
            $scadenza = $this->prenotazione->pagareEntro()?->format('d/m/Y H:i');

            // Con un termine scelto dalla segreteria le ore possono essere di più
            $this->perPagare($message->line(match (true) {
                $scadenza === null => __('Per confermare i posti completa il pagamento di € :importo.', ['importo' => $importo]),
                $this->prenotazione->account_id === null || $this->prenotazione->scadenza_pagamento_at->gt(now()->addDays(2)) => __('Per confermare i posti completa il pagamento di € :importo entro il :scadenza.', ['importo' => $importo, 'scadenza' => $scadenza]),
                default => __('Per confermare i posti completa il pagamento di € :importo entro il :scadenza (hai 24 ore).', ['importo' => $importo, 'scadenza' => $scadenza]),
            }), __('Paga ora'))
                ->line(__('Se non paghi entro la scadenza i posti verranno liberati per il prossimo in coda.'));
        } else {
            $this->pulsante($message->line(__('La prenotazione è confermata: non devi fare altro.')), __('Vedi la prenotazione'), $this->urlDettaglio())
                ->line(__('Presenta il QR code del biglietto all\'ingresso per il check-in.'));
        }

        return $message->salutation(__('A presto!'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'prenotazione_promossa'] + $this->datiBase() + [
            'promossa_at' => $this->prenotazione->promossa_at?->toIso8601String(),
            'scadenza_pagamento_at' => $this->prenotazione->scadenza_pagamento_at?->toIso8601String(),
        ];
    }
}
