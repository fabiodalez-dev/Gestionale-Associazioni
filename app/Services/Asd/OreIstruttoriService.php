<?php

namespace App\Services\Asd;

use App\Models\CorsoIstruttore;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\OraIstruttore;
use App\Models\Utente;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ore degli istruttori (modalità ASD/SSD, issue #83, fase 4).
 *
 * Le lezioni svolte si propongono e si registrano con un clic: una lezione
 * conta per l'istruttore indicato sulla lezione o, se la lezione non ne ha
 * uno, per tutti gli istruttori assegnati al corso. Durata = fine meno
 * inizio della lezione (un'ora se manca la fine). Le ore si possono anche
 * inserire a mano.
 *
 * L'importo si fissa alla registrazione: ore × tariffa con il compenso
 * orario, la tariffa con il compenso fisso a lezione, zero con il compenso
 * a percentuale o senza compenso (le ore restano per il registro). La
 * tariffa del corso (corso_istruttore) prevale su quella dell'istruttore.
 * Le ore già liquidate non si modificano né si eliminano.
 */
class OreIstruttoriService
{
    /** Lezioni proposte al massimo, le più vecchie per prime. */
    public const MASSIMO_PROPOSTE = 200;

    /** Fin dove si cercano le lezioni svolte non registrate. */
    public const GIORNI_PROPOSTE = 365;

    /** Durata di una lezione senza ora di fine. */
    public const ORE_LEZIONE_DEFAULT = 1.0;

    /** Oltre questa durata una lezione non si registra in automatico. */
    public const MASSIMO_MINUTI_LEZIONE = 24 * 60;

    /**
     * Lezioni svolte e non ancora registrate per l'istruttore.
     *
     * @return Collection<int, Evento>
     */
    public function lezioniDaRegistrare(Istruttore $istruttore, ?CarbonInterface $adesso = null): Collection
    {
        $adesso ??= now();
        $corsi = $this->corsiAssegnati($istruttore);

        return Evento::query()->withoutGlobalScopes()
            ->with(['corso' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()->select('id', 'nome')])
            ->where('associazione_id', $istruttore->associazione_id)
            ->whereNull('deleted_at')
            ->whereNotNull('corso_id')
            ->where('stato_pubblicazione', '!=', Evento::STATO_BOZZA)
            ->where(function (Builder $q) use ($istruttore, $corsi): void {
                $q->where('istruttore_id', $istruttore->id)
                    ->orWhere(fn (Builder $w) => $w->whereNull('istruttore_id')->whereIn('corso_id', $corsi));
            })
            ->where('data_evento', '>=', $adesso->copy()->subDays(self::GIORNI_PROPOSTE)->startOfDay())
            ->where(function (Builder $q) use ($adesso): void {
                // Svolta = finita; senza ora di fine, cominciata
                $q->where('data_fine', '<=', $adesso)
                    ->orWhere(fn (Builder $w) => $w->whereNull('data_fine')->where('data_evento', '<=', $adesso));
            })
            ->whereNotIn('id', OraIstruttore::query()->withoutGlobalScopes()
                ->select('evento_id')
                ->where('istruttore_id', $istruttore->id)
                ->whereNotNull('evento_id'))
            ->orderBy('data_evento')
            ->limit(self::MASSIMO_PROPOSTE)
            ->get();
    }

    /**
     * Registra le lezioni scelte tra quelle proposte; le altre (di altri
     * istruttori, future, già registrate) sono ignorate. Restituisce il
     * numero di lezioni registrate.
     *
     * @param  list<string>  $eventoIds
     */
    public function registraLezioni(Istruttore $istruttore, array $eventoIds, ?Utente $operatore = null): int
    {
        $lezioni = $this->lezioniDaRegistrare($istruttore)->whereIn('id', $eventoIds);
        $registrate = 0;

        // Una lezione di oltre 24 ore è quasi sempre un orario sbagliato:
        // niente registrazione automatica (né troncata), si corregge la
        // lezione o si inseriscono le ore a mano
        $troppoLunga = $lezioni->first(fn (Evento $l) => $this->durataMinuti($l) > self::MASSIMO_MINUTI_LEZIONE);
        if ($troppoLunga !== null) {
            throw ValidationException::withMessages([
                'lezioni' => 'La lezione del '.$troppoLunga->data_evento->format('d/m/Y').' dura più di 24 ore: correggi l\'orario della lezione o registra le ore a mano.',
            ]);
        }

        foreach ($lezioni as $lezione) {
            $ore = $this->durataOre($lezione);
            $tariffa = $this->tariffa($istruttore, $lezione->corso_id);

            try {
                DB::transaction(fn () => OraIstruttore::query()->create([
                    'associazione_id' => $istruttore->associazione_id,
                    'istruttore_id' => $istruttore->id,
                    'corso_id' => $lezione->corso_id,
                    'evento_id' => $lezione->id,
                    'data' => $lezione->data_evento->toDateString(),
                    'ore' => $ore,
                    'tariffa_applicata' => $tariffa,
                    'importo' => $this->importo($istruttore, $ore, $tariffa),
                    'origine' => OraIstruttore::ORIGINE_LEZIONE,
                    'registrato_da' => $operatore?->id,
                ]));
                $registrate++;
            } catch (UniqueConstraintViolationException) {
                // Registrata nel frattempo da un'altra richiesta
            }
        }

        return $registrate;
    }

    /**
     * Ore inserite a mano. Senza importo lo calcola dalla tariffa (del
     * corso, se indicato).
     */
    public function registraManuale(
        Istruttore $istruttore,
        CarbonInterface $data,
        float $ore,
        ?string $corsoId = null,
        ?float $importo = null,
        ?string $note = null,
        ?Utente $operatore = null,
    ): OraIstruttore {
        if ($corsoId !== null && ! in_array($corsoId, $this->corsiAssegnati($istruttore), true)) {
            throw ValidationException::withMessages(['corso_id' => 'Il corso scelto non è assegnato all\'istruttore.']);
        }

        $tariffa = $this->tariffa($istruttore, $corsoId);
        // Le ore salvate e quelle dell'importo sono le stesse
        $ore = round($ore, 2);

        return OraIstruttore::query()->create([
            'associazione_id' => $istruttore->associazione_id,
            'istruttore_id' => $istruttore->id,
            'corso_id' => $corsoId,
            'data' => $data->toDateString(),
            'ore' => $ore,
            'tariffa_applicata' => $tariffa,
            'importo' => $importo !== null ? round($importo, 2) : $this->importo($istruttore, $ore, $tariffa),
            'origine' => OraIstruttore::ORIGINE_MANUALE,
            'note' => $note,
            'registrato_da' => $operatore?->id,
        ]);
    }

    /**
     * Elimina ore non ancora liquidate (riletta sotto lock: una
     * liquidazione concorrente può averle appena prese).
     */
    public function elimina(OraIstruttore $ora): void
    {
        DB::transaction(function () use ($ora): void {
            $bloccata = OraIstruttore::query()->withoutGlobalScopes()->whereKey($ora->id)->lockForUpdate()->first();
            if ($bloccata === null) {
                return;
            }
            if ($bloccata->isLiquidata()) {
                throw ValidationException::withMessages(['ora' => 'Ore già liquidate: elimina prima il compenso.']);
            }
            $bloccata->delete();
        });
    }

    /** Tariffa per il corso (se l'assegnazione ne ha una) o dell'istruttore. */
    public function tariffa(Istruttore $istruttore, ?string $corsoId): ?float
    {
        if ($corsoId !== null) {
            $propria = CorsoIstruttore::query()->withoutGlobalScopes()
                ->where('istruttore_id', $istruttore->id)
                ->where('corso_id', $corsoId)
                ->value('tariffa_oraria');
            if ($propria !== null) {
                return (float) $propria;
            }
        }

        return $istruttore->tariffa_oraria !== null ? (float) $istruttore->tariffa_oraria : null;
    }

    public function importo(Istruttore $istruttore, float $ore, ?float $tariffa): float
    {
        if ($tariffa === null) {
            return 0.0;
        }

        return match ($istruttore->tipo_compenso) {
            Istruttore::COMPENSO_ORARIO => round($ore * $tariffa, 2),
            Istruttore::COMPENSO_FISSO_LEZIONE => round($tariffa, 2),
            default => 0.0,
        };
    }

    public function durataOre(Evento $lezione): float
    {
        $minuti = $this->durataMinuti($lezione);

        return $minuti === null ? self::ORE_LEZIONE_DEFAULT : round($minuti / 60, 2);
    }

    /** Minuti tra inizio e fine; null senza un'ora di fine valida. */
    private function durataMinuti(Evento $lezione): ?float
    {
        if ($lezione->data_fine === null || $lezione->data_fine->lte($lezione->data_evento)) {
            return null;
        }

        return (float) $lezione->data_evento->diffInMinutes($lezione->data_fine);
    }

    /**
     * @return list<string>
     */
    public function corsiAssegnati(Istruttore $istruttore): array
    {
        return CorsoIstruttore::query()->withoutGlobalScopes()
            ->where('istruttore_id', $istruttore->id)
            ->pluck('corso_id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();
    }
}
