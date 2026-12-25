<?php

namespace App\Services\Pagamenti\Gateways;

use App\Models\PaymentGatewaySetting;
use App\Models\RimborsoPrenotazione;
use App\Services\Pagamenti\EsitoRimborso;

/**
 * Gateway che sa restituire un pagamento. Nessuno dei due metodi solleva
 * eccezioni: ciò che non è una risposta chiara è un esito incerto.
 */
interface RimborsaOnline
{
    /** Chiede il rimborso una volta sola, con la chiave di idempotenza del rimborso. */
    public function rimborsa(PaymentGatewaySetting $config, RimborsoPrenotazione $rimborso, string $transazione): EsitoRimborso;

    /** Legge com'è finito, senza chiedere altro denaro. */
    public function statoRimborso(PaymentGatewaySetting $config, RimborsoPrenotazione $rimborso, string $transazione): EsitoRimborso;
}
