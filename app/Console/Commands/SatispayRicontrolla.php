<?php

namespace App\Console\Commands;

use App\Models\PagamentoSatispay;
use App\Services\Pagamenti\PaymentService;
use Illuminate\Console\Command;

/**
 * Rilegge da Satispay i pagamenti ancora aperti: se la notifica non è arrivata
 * o non è stata elaborata, l'incasso si registra qui.
 */
class SatispayRicontrolla extends Command
{
    /** Dopo una settimana un pagamento mai concluso si abbandona. */
    private const GIORNI = 7;

    protected $signature = 'satispay:ricontrolla';

    protected $description = 'Ricontrolla i pagamenti Satispay ancora aperti';

    public function handle(PaymentService $pagamenti): int
    {
        PagamentoSatispay::allTenants()->whereNull('chiuso_il')->where('created_at', '<', now()->subDays(self::GIORNI))->update(['chiuso_il' => now()]);

        $aperti = PagamentoSatispay::allTenants()->whereNull('chiuso_il')->where('created_at', '<', now()->subMinutes(2))->orderBy('created_at')->limit(500)->get();
        foreach ($aperti as $aperto) {
            try {
                $pagamenti->handleSatispay($aperto->associazione_id, $aperto->pagamento_id);
            } catch (\Throwable $e) {
                // Uno non riuscito non ferma gli altri: si riprova al prossimo giro
                report($e);
            }
        }
        $this->info('Pagamenti Satispay ricontrollati: '.$aperti->count());

        return self::SUCCESS;
    }
}
