<?php

namespace App\Console\Commands;

use App\Models\SmtpSetting;
use App\Services\Email\ControlloDominioPosta;
use Illuminate\Console\Command;

/**
 * Ripete una volta al mese il controllo del dominio di posta per chi l'ha già
 * fatto almeno una volta. Gira ogni giorno su poche associazioni, così il DNS
 * lento di una non ferma le altre attività.
 */
class ControllaDominiPosta extends Command
{
    private const PER_GIRO = 20;

    protected $signature = 'email:controlla-domini';

    protected $description = 'Ricontrolla SPF, DKIM e DMARC dei domini di posta già controllati più di un mese fa';

    public function handle(ControlloDominioPosta $controllo): int
    {
        if (! $controllo->disponibile()) {
            $this->info('Lettura del DNS non disponibile su questo server.');

            return self::SUCCESS;
        }

        SmtpSetting::allTenants()
            ->where('controllo_dominio_il', '<', now()->subMonth())
            ->orderBy('controllo_dominio_il')
            ->limit(self::PER_GIRO)
            ->get()
            ->each(fn (SmtpSetting $posta) => $controllo->controlla($posta, mensile: true));

        return self::SUCCESS;
    }
}
