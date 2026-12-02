<?php

namespace App\Observers;

use App\Models\Prenotazione;
use App\Services\Economia\EstrattoContoService;

/**
 * Estratto conto del socio (issue #61): le prenotazioni a pagamento degli
 * eventi diventano addebiti, pagamenti e storni, come le quote. Le
 * prenotazioni gratuite si saltano finché il loro importo non cambia.
 */
class PrenotazioneObserver
{
    public function __construct(private readonly EstrattoContoService $estrattoConto) {}

    public function saved(Prenotazione $prenotazione): void
    {
        if ((float) $prenotazione->importo_totale <= 0 && ! $prenotazione->wasChanged('importo_totale')) {
            return;
        }

        if ($prenotazione->wasRecentlyCreated || $prenotazione->wasChanged(['stato', 'importo_totale', 'pagata_at', 'account_id'])) {
            $this->estrattoConto->sincronizzaPrenotazione($prenotazione);
        }
    }

    public function deleted(Prenotazione $prenotazione): void
    {
        $this->estrattoConto->sincronizzaPrenotazione($prenotazione, eliminata: true);
    }
}
