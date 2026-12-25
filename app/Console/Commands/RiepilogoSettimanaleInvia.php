<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Models\PreferenzaRiepilogo;
use App\Notifications\Operativita\RiepilogoSettimanaleNotification;
use App\Services\Dashboard\RiepilogoSettimanale;
use Illuminate\Console\Command;
use Throwable;

/**
 * Manda il riepilogo della settimana a chi l'ha acceso dal profilo, nel suo
 * giorno. Se quel giorno il cron non gira, parte il giorno dopo.
 */
class RiepilogoSettimanaleInvia extends Command
{
    protected $signature = 'riepilogo:settimanale';

    protected $description = 'Manda il riepilogo settimanale a chi l\'ha acceso dal profilo';

    public function handle(RiepilogoSettimanale $riepilogo): int
    {
        $oggi = now('Europe/Rome');
        $settimana = PreferenzaRiepilogo::settimana($oggi);
        $daFare = fn () => PreferenzaRiepilogo::allTenants()->where('giorno', '<=', $oggi->isoWeekday())
            ->where(fn ($q) => $q->whereNull('settimana')->orWhere('settimana', '!=', $settimana));
        $associazioni = Associazione::query()->where('attiva', true)->get()->keyBy('id');
        $inviati = 0;

        foreach ($daFare()->with('utente')->orderBy('id')->get() as $preferenza) {
            $utente = $preferenza->utente;
            $associazione = $associazioni->get($preferenza->associazione_id);
            if ($associazione === null || $utente === null || ! $utente->attivo || blank($utente->email)
                || (! $utente->isSuperAdmin() && $utente->associazione_id !== $associazione->id)) {
                continue;
            }
            // Prima si segna la settimana, poi si manda: due giri insieme non ne mandano due
            if ($daFare()->whereKey($preferenza->id)->update(['settimana' => $settimana]) === 0) {
                continue;
            }

            try {
                $righe = $riepilogo->calcola($utente, $associazione);
                if ($righe !== []) {
                    $utente->notify(new RiepilogoSettimanaleNotification($associazione, $righe));
                    $inviati++;
                }
            } catch (Throwable $e) {
                // Un errore per una persona non ferma le altre; per lei si riprova al prossimo giro
                report($e);
                PreferenzaRiepilogo::allTenants()->whereKey($preferenza->id)->update(['settimana' => $preferenza->settimana]);
            }
        }

        $this->info("Riepiloghi inviati: {$inviati}");

        return self::SUCCESS;
    }
}
