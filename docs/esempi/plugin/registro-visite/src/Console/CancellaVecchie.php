<?php

namespace Plugin\RegistroVisite\Console;

use App\Plugin\DoveAttivo;
use Illuminate\Console\Command;
use Plugin\RegistroVisite\Models\Impostazione;
use Plugin\RegistroVisite\Models\Visita;

/** Ogni notte, dove il plugin vale e l'associazione ha scelto dopo quanti mesi cancellare. */
class CancellaVecchie extends Command
{
    protected $signature = 'registro-visite:cancella-vecchie';

    protected $description = 'Cancella le visite più vecchie dei mesi scelti da ogni associazione';

    public function handle(DoveAttivo $dove): int
    {
        $cancellate = 0;
        foreach ($dove->associazioni('registro-visite') as $associazione) {
            // Qui nessuno ha aperto un'associazione: ogni lettura dice di quale
            $mesi = Impostazione::query()->forAssociazione($associazione->id)->first()?->mesi;
            if ($mesi !== null) {
                $cancellate += Visita::query()->forAssociazione($associazione->id)
                    ->where('giorno', '<', now('Europe/Rome')->subMonthsNoOverflow($mesi)->toDateString())->delete();
            }
        }
        $this->info("Visite cancellate: {$cancellate}.");

        return self::SUCCESS;
    }
}
