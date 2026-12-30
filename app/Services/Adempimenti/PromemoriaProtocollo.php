<?php

namespace App\Services\Adempimenti;

use App\Models\Associazione;
use App\Models\RegistrazioneProtocollo;
use App\Models\Utente;
use App\Notifications\Adempimenti\TerminiProtocolloNotification;
use App\Settings\ProtocolloSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Promemoria dei termini di risposta del protocollo, per le associazioni che
 * l'hanno acceso: un'email sette giorni prima, una volta sola per ogni termine.
 */
class PromemoriaProtocollo
{
    public const GIORNI = 7;

    /** @return int quanti termini sono stati ricordati */
    public function manda(): int
    {
        $oggi = CarbonImmutable::parse(now('Europe/Rome')->toDateString());

        // Da oggi in poi: accendendolo non arrivano avvisi per i termini già passati
        return RegistrazioneProtocollo::allTenants()->daRiscontrare()->whereNull('promemoria_inviato_at')
            ->whereDate('scadenza_il', '>=', $oggi->toDateString())->whereDate('scadenza_il', '<=', $oggi->addDays(self::GIORNI)->toDateString())
            ->orderBy('scadenza_il')->get()->groupBy('associazione_id')
            ->sum(function (Collection $termini, string $associazioneId): int {
                // Un errore in un'associazione non ferma le altre
                try {
                    return $this->avvisa(Associazione::query()->where('attiva', true)->find($associazioneId), $termini);
                } catch (\Throwable $e) {
                    report($e);

                    return 0;
                }
            });
    }

    /** @param  Collection<int, RegistrazioneProtocollo>  $termini */
    private function avvisa(?Associazione $associazione, Collection $termini): int
    {
        if ($associazione === null || ! $associazione->impostazioni(ProtocolloSettings::class)->promemoria) {
            return 0;
        }
        // Chi può occuparsene: il protocollo lo vedono anche i consiglieri, che non rispondono
        $destinatari = Utente::query()->where('associazione_id', $associazione->id)->conAccesso()->get()
            ->filter(fn (Utente $u): bool => $u->can('viewAny', RegistrazioneProtocollo::class) && $u->can('update', $termini->first()));
        if ($destinatari->isEmpty()) {
            return 0;
        }
        // Ogni riga si prende una volta sola, anche con due giri insieme
        $presi = $termini->filter(fn (RegistrazioneProtocollo $r): bool => RegistrazioneProtocollo::allTenants()->whereKey($r->id)
            ->whereNull('promemoria_inviato_at')->toBase()->update(['promemoria_inviato_at' => now()]) === 1);
        if ($presi->isNotEmpty()) {
            Notification::send($destinatari, new TerminiProtocolloNotification($associazione, $presi->map(fn (RegistrazioneProtocollo $r): array => [
                'numero' => $r->numero_completo,
                'data' => (string) $r->scadenza_il?->format('d/m/Y'),
            ])->values()->all()));
        }

        return $presi->count();
    }
}
