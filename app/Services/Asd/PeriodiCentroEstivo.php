<?php

namespace App\Services\Asd;

use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\IscrizioneCorsoPeriodo;
use App\Models\PeriodoCorso;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Periodi datati dei centri estivi (modalità ASD/SSD, issue #83): scelta
 * dei periodi all'iscrizione e posti per periodo (vuoti = illimitati).
 * Un corso con periodi conta i posti periodo per periodo, non sul corso:
 * due bambini in settimane diverse non si tolgono il posto. Le letture
 * dei posti vanno fatte sotto il lock della riga del corso (CorsiService).
 */
class PeriodiCentroEstivo
{
    public function haPeriodi(Corso $corso): bool
    {
        return PeriodoCorso::query()->withoutGlobalScopes()
            ->where('corso_id', $corso->id)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * Periodi scelti: solo quelli del corso, non eliminati (un id di un
     * altro corso o di un'altra associazione è rifiutato). In ordine di data.
     *
     * @param  iterable<PeriodoCorso|string>  $periodi
     * @return Collection<int, PeriodoCorso>
     */
    public function delCorso(Corso $corso, iterable $periodi): Collection
    {
        $ids = collect($periodi)->map(fn ($p) => $p instanceof PeriodoCorso ? $p->id : (string) $p)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $trovati = PeriodoCorso::query()->withoutGlobalScopes()
            ->where('corso_id', $corso->id)
            ->where('associazione_id', $corso->associazione_id)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->orderBy('data_inizio')
            ->orderBy('nome')
            ->sharedLock()
            ->get();

        if ($trovati->count() !== $ids->count()) {
            throw ValidationException::withMessages(['periodi' => 'Uno dei periodi scelti non è del centro estivo o non è più disponibile.']);
        }

        return $trovati->values();
    }

    /** Iscrizioni che occupano un posto nel periodo (attive o sospese), esclusa $esclusa. */
    public function postiOccupati(PeriodoCorso $periodo, ?string $esclusa = null): int
    {
        return IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()
            ->where('periodo_id', $periodo->id)
            ->whereIn('iscrizione_id', IscrizioneCorso::query()->withoutGlobalScopes()
                ->occupanoPosto()
                ->when($esclusa !== null, fn ($q) => $q->whereKeyNot($esclusa))
                ->select('id'))
            ->count();
    }

    /**
     * Periodi (tra quelli dati) che non hanno più posto per un'altra
     * iscrizione.
     *
     * @param  Collection<int, PeriodoCorso>  $periodi
     * @return Collection<int, PeriodoCorso>
     */
    public function alCompleto(Collection $periodi, ?string $esclusa = null): Collection
    {
        return $periodi
            ->filter(fn (PeriodoCorso $p): bool => $p->posti !== null && $this->postiOccupati($p, $esclusa) >= $p->posti)
            ->values();
    }

    /**
     * Periodi ancora a listino scelti dall'iscrizione (quelli eliminati non
     * contano più per i posti).
     *
     * @return Collection<int, PeriodoCorso>
     */
    public function attualiDi(IscrizioneCorso $iscrizione): Collection
    {
        return PeriodoCorso::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()
                ->where('iscrizione_id', $iscrizione->id)
                ->whereNotNull('periodo_id')
                ->select('periodo_id'))
            ->orderBy('data_inizio')
            ->get()
            ->values();
    }

    /** L'iscrizione ha periodi scelti (centro estivo a periodi)? */
    public function conPeriodi(IscrizioneCorso $iscrizione): bool
    {
        return IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()->where('iscrizione_id', $iscrizione->id)->exists();
    }

    /**
     * "Il periodo Settimana 2 è al completo." / "I periodi Settimana 1, Settimana 3 sono al completo."
     *
     * @param  Collection<int, PeriodoCorso>  $pieni
     */
    public static function messaggioAlCompleto(Collection $pieni): string
    {
        $nomi = $pieni->pluck('nome')->implode(', ');

        return $pieni->count() === 1 ? "Il periodo {$nomi} è al completo." : "I periodi {$nomi} sono al completo.";
    }
}
