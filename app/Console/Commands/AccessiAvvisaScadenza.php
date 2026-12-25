<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Models\Utente;
use App\Notifications\Struttura\AccessoInScadenzaNotification;
use Illuminate\Console\Command;

/**
 * Avvisa gli amministratori quando l'accesso di un operatore sta per finire.
 * Una volta sola per data: se la data cambia si avvisa di nuovo.
 */
class AccessiAvvisaScadenza extends Command
{
    private const GIORNI = 7;

    protected $signature = 'accessi:avvisa-scadenza';

    protected $description = 'Avvisa gli amministratori degli accessi che finiscono entro una settimana';

    public function handle(): int
    {
        $oggi = now('Europe/Rome')->startOfDay();
        $avvisati = 0;
        $utenti = Utente::query()->where('ruolo', Utente::RUOLO_OPERATORE)->where('attivo', true)
            ->whereDate('accesso_fino_al', '>=', $oggi->toDateString())
            ->whereDate('accesso_fino_al', '<=', $oggi->copy()->addDays(self::GIORNI)->toDateString())
            ->where(fn ($q) => $q->whereNull('accesso_avvisato_per')->orWhereColumn('accesso_avvisato_per', '!=', 'accesso_fino_al'))
            ->get();

        foreach ($utenti as $utente) {
            $associazione = Associazione::query()->find($utente->associazione_id);
            // Si segna prima di scrivere: due esecuzioni insieme non mandano due avvisi
            $preso = Utente::query()->whereKey($utente->id)
                ->where(fn ($q) => $q->whereNull('accesso_avvisato_per')->orWhereColumn('accesso_avvisato_per', '!=', 'accesso_fino_al'))
                ->toBase()->update(['accesso_avvisato_per' => $utente->getRawOriginal('accesso_fino_al')]);
            if ($associazione === null || $preso === 0) {
                continue;
            }
            $avviso = new AccessoInScadenzaNotification($associazione, $utente->nome_completo, (string) $utente->accesso_fino_al?->format('d/m/Y'));
            foreach (Utente::query()->where('associazione_id', $associazione->id)->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get() as $admin) {
                rescue(fn () => $admin->notify($avviso));
            }
            $avvisati++;
        }
        $this->info("Accessi in scadenza segnalati: {$avvisati}.");

        return self::SUCCESS;
    }
}
