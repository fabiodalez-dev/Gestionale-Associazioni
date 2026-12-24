<?php

namespace App\Services\Asd;

use App\Models\Carnet;
use App\Models\CompensoIstruttore;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\Movimento;
use App\Models\OraIstruttore;
use App\Models\Quota;
use App\Models\Utente;
use App\Services\Economia\PrimaNotaService;
use App\Support\ParolaDocente;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Liquidazione e pagamento dei compensi degli istruttori (modalità ASD/SSD,
 * issue #83, fase 4).
 *
 * Un compenso copre un periodo [dal, al] e somma:
 * - le ore registrate fino al giorno "al" e non ancora liquidate (anche
 *   quelle di periodi precedenti registrate in ritardo);
 * - la percentuale sugli incassi dei corsi assegnati all'istruttore.
 *
 * Base della percentuale, per ciascun corso: le quote PAGATE con data di
 * pagamento nel periodo, di categoria corso, centro estivo o carnet, che
 * nascono da un'iscrizione a quel corso (riferimento IscrizioneCorso) o da
 * un carnet di quel corso (riferimento Carnet con corso_id). Le quote
 * associative non contano mai. Ogni istruttore del corso calcola la sua
 * percentuale sull'intera base. La percentuale è quella dell'assegnazione
 * al corso o, se vuota, quella dell'istruttore con compenso a percentuale.
 *
 * Due compensi dello stesso istruttore non possono sovrapporsi: così la
 * stessa base non si paga due volte, e le ore liquidate restano legate al
 * loro compenso. Il pagamento crea una sola uscita in prima nota (origine
 * il compenso, unique a DB); annullarlo la elimina.
 */
class CompensiService
{
    /** Categorie delle quote che formano la base della percentuale. */
    public const CATEGORIE_BASE = [
        Quota::CATEGORIA_CORSO,
        Quota::CATEGORIA_CENTRO_ESTIVO,
        Quota::CATEGORIA_CARNET,
    ];

    public function __construct(private readonly PrimaNotaService $primaNota) {}

    /**
     * Calcolo del compenso del periodo, senza salvare nulla.
     *
     * @return array{ore: Collection<int, OraIstruttore>, ore_totali: float, importo_ore: float, percentuali: list<array{corso: Corso, base: float, percentuale: float, importo: float}>, base_percentuale: float|null, importo_percentuale: float, importo_totale: float}
     */
    public function calcola(Istruttore $istruttore, CarbonInterface $dal, CarbonInterface $al, bool $blocca = false): array
    {
        /** @var Collection<int, OraIstruttore> $ore */
        $ore = OraIstruttore::query()->withoutGlobalScopes()
            ->with(['corso' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()->select('id', 'nome')])
            ->where('istruttore_id', $istruttore->id)
            ->whereNull('compenso_id')
            ->whereDate('data', '<=', $al->toDateString())
            ->orderBy('data')
            ->when($blocca, fn ($q) => $q->lockForUpdate())
            ->get();

        $percentuali = [];
        $assegnazioni = CorsoIstruttore::query()->withoutGlobalScopes()
            ->with(['corso' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()])
            ->where('istruttore_id', $istruttore->id)
            ->get();
        foreach ($assegnazioni as $assegnazione) {
            $percentuale = $this->percentuale($istruttore, $assegnazione);
            if ($percentuale === null || $assegnazione->corso === null) {
                continue;
            }
            $base = $this->incassiCorso($assegnazione->corso, $dal, $al);
            $percentuali[] = [
                'corso' => $assegnazione->corso,
                'base' => $base,
                'percentuale' => $percentuale,
                'importo' => round($base * $percentuale / 100, 2),
            ];
        }

        $importoOre = round((float) $ore->sum(fn (OraIstruttore $o) => (float) $o->importo), 2);
        $importoPercentuale = round(array_sum(array_column($percentuali, 'importo')), 2);

        return [
            'ore' => $ore,
            'ore_totali' => round((float) $ore->sum(fn (OraIstruttore $o) => (float) $o->ore), 2),
            'importo_ore' => $importoOre,
            'percentuali' => $percentuali,
            'base_percentuale' => $percentuali === [] ? null : round(array_sum(array_column($percentuali, 'base')), 2),
            'importo_percentuale' => $importoPercentuale,
            'importo_totale' => round($importoOre + $importoPercentuale, 2),
        ];
    }

    /**
     * Liquida il periodo: crea il compenso e vi lega le ore. Rifiuta un
     * periodo che si sovrappone a un altro compenso dell'istruttore o senza
     * nulla da liquidare.
     */
    public function liquida(Istruttore $istruttore, CarbonInterface $dal, CarbonInterface $al, ?string $note = null): CompensoIstruttore
    {
        if ($al->lt($dal)) {
            throw ValidationException::withMessages(['periodo_al' => 'La fine del periodo deve essere dopo l\'inizio.']);
        }

        return DB::transaction(function () use ($istruttore, $dal, $al, $note): CompensoIstruttore {
            // Lock sull'istruttore: due liquidazioni contemporanee si mettono in fila
            Istruttore::query()->withoutGlobalScopes()->whereKey($istruttore->id)->lockForUpdate()->first();

            /** @var CompensoIstruttore|null $sovrapposto */
            $sovrapposto = CompensoIstruttore::query()->withoutGlobalScopes()
                ->where('istruttore_id', $istruttore->id)
                ->whereDate('periodo_dal', '<=', $al->toDateString())
                ->whereDate('periodo_al', '>=', $dal->toDateString())
                ->first();
            if ($sovrapposto !== null) {
                throw ValidationException::withMessages([
                    'periodo_dal' => 'Il periodo si sovrappone al compenso dal '.$sovrapposto->periodo_dal->format('d/m/Y')
                        .' al '.$sovrapposto->periodo_al->format('d/m/Y').'.',
                ]);
            }

            // Ore da liquidare lette con il lock, e gli importi dalla stessa
            // lettura: una modifica o un'eliminazione concorrente
            // (OreIstruttoriService::modifica/elimina) aspetta e poi le trova
            // liquidate, oppure finisce prima e qui si vede già il risultato.
            // Una lettura bloccante legge l'ultima versione salvata, non lo
            // snapshot della transazione (REPEATABLE READ di MySQL)
            $calcolo = $this->calcola($istruttore, $dal, $al, blocca: true);
            if ($calcolo['ore']->isEmpty() && $calcolo['importo_totale'] <= 0) {
                throw ValidationException::withMessages(['periodo_dal' => 'Nel periodo non ci sono ore né incassi da liquidare.']);
            }

            $compenso = CompensoIstruttore::query()->create([
                'associazione_id' => $istruttore->associazione_id,
                'istruttore_id' => $istruttore->id,
                'periodo_dal' => $dal->toDateString(),
                'periodo_al' => $al->toDateString(),
                'ore_totali' => $calcolo['ore_totali'],
                'importo_ore' => $calcolo['importo_ore'],
                'base_percentuale' => $calcolo['base_percentuale'],
                'importo_percentuale' => $calcolo['importo_percentuale'],
                'importo_totale' => $calcolo['importo_totale'],
                'note' => $note,
            ]);

            $collegate = OraIstruttore::query()->withoutGlobalScopes()
                ->whereIn('id', $calcolo['ore']->modelKeys())
                ->whereNull('compenso_id')
                ->update(['compenso_id' => $compenso->id]);

            // Il compenso vale solo se paga esattamente le ore calcolate:
            // se nel frattempo qualcuna è sparita o è stata liquidata, tutto
            // torna indietro e si ricalcola
            if ($collegate !== $calcolo['ore']->count()) {
                throw ValidationException::withMessages(['periodo_dal' => ParolaDocente::in('Le ore dell\'istruttore sono cambiate durante la liquidazione: riprova.')]);
            }

            return $compenso;
        });
    }

    /**
     * Segna il compenso pagato e registra l'uscita in prima nota (una sola:
     * un secondo invio è rifiutato, l'unique sull'origine fa il resto).
     */
    public function registraPagamento(CompensoIstruttore $compenso, CarbonInterface $data, ?string $metodo, ?Utente $operatore = null): ?Movimento
    {
        return DB::transaction(function () use ($compenso, $data, $metodo, $operatore): ?Movimento {
            /** @var CompensoIstruttore $bloccato */
            $bloccato = CompensoIstruttore::query()->withoutGlobalScopes()->whereKey($compenso->id)->lockForUpdate()->firstOrFail();
            if ($bloccato->isPagato()) {
                throw ValidationException::withMessages(['data_pagamento' => 'Il compenso risulta già pagato il '.$bloccato->data_pagamento?->format('d/m/Y').'.']);
            }

            $bloccato->forceFill([
                'data_pagamento' => $data->toDateString(),
                'metodo' => $metodo,
            ])->save();
            $compenso->setRawAttributes($bloccato->getAttributes(), true);

            return $this->primaNota->registraPagamentoCompenso($bloccato, $operatore?->id);
        });
    }

    /**
     * Torna "da pagare": elimina l'uscita automatica di prima nota.
     */
    public function annullaPagamento(CompensoIstruttore $compenso): void
    {
        DB::transaction(function () use ($compenso): void {
            /** @var CompensoIstruttore $bloccato */
            $bloccato = CompensoIstruttore::query()->withoutGlobalScopes()->whereKey($compenso->id)->lockForUpdate()->firstOrFail();

            $this->eliminaMovimento($bloccato);
            $bloccato->forceFill(['data_pagamento' => null, 'metodo' => null])->save();
            $compenso->setRawAttributes($bloccato->getAttributes(), true);
        });
    }

    /**
     * Elimina un compenso non pagato: le sue ore tornano da liquidare.
     */
    public function elimina(CompensoIstruttore $compenso): void
    {
        DB::transaction(function () use ($compenso): void {
            $bloccato = CompensoIstruttore::query()->withoutGlobalScopes()->whereKey($compenso->id)->lockForUpdate()->first();
            if ($bloccato === null) {
                return;
            }
            if ($bloccato->isPagato()) {
                throw ValidationException::withMessages(['compenso' => 'Il compenso è pagato: annulla prima il pagamento.']);
            }
            // Istruttore eliminato: le ore tornerebbero da liquidare senza
            // una scheda da cui liquidarle
            // (withoutGlobalScopes toglie anche il filtro del cestino: deleted_at esplicito)
            if (! Istruttore::query()->withoutGlobalScopes()->whereKey($bloccato->istruttore_id)->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['compenso' => ParolaDocente::in('L\'istruttore è stato eliminato: il compenso non si può più eliminare.')]);
            }

            OraIstruttore::query()->withoutGlobalScopes()
                ->where('compenso_id', $bloccato->id)
                ->update(['compenso_id' => null]);
            $bloccato->delete();
        });
    }

    /**
     * Percentuale dell'istruttore sul corso: quella dell'assegnazione o, se
     * vuota, quella dell'istruttore con compenso a percentuale.
     */
    public function percentuale(Istruttore $istruttore, CorsoIstruttore $assegnazione): ?float
    {
        if ($assegnazione->percentuale !== null) {
            return (float) $assegnazione->percentuale;
        }

        if ($istruttore->tipo_compenso === Istruttore::COMPENSO_PERCENTUALE && $istruttore->percentuale !== null) {
            return (float) $istruttore->percentuale;
        }

        return null;
    }

    /**
     * Incassi del corso nel periodo (base della percentuale): vedi il
     * commento della classe.
     */
    public function incassiCorso(Corso $corso, CarbonInterface $dal, CarbonInterface $al): float
    {
        $iscrizioni = IscrizioneCorso::query()->withoutGlobalScopes()->select('id')->where('corso_id', $corso->id);
        $carnet = Carnet::query()->withoutGlobalScopes()->select('id')->where('corso_id', $corso->id);

        $totale = Quota::query()->withoutGlobalScopes()
            ->where('associazione_id', $corso->associazione_id)
            ->whereIn('categoria', self::CATEGORIE_BASE)
            ->whereNotNull('data_pagamento')
            ->whereDate('data_pagamento', '>=', $dal->toDateString())
            ->whereDate('data_pagamento', '<=', $al->toDateString())
            ->where(function (Builder $q) use ($iscrizioni, $carnet): void {
                $q->where(fn (Builder $w) => $w->where('riferimento_type', (new IscrizioneCorso)->getMorphClass())->whereIn('riferimento_id', $iscrizioni))
                    ->orWhere(fn (Builder $w) => $w->where('riferimento_type', (new Carnet)->getMorphClass())->whereIn('riferimento_id', $carnet));
            })
            ->sum('importo');

        return round((float) $totale, 2);
    }

    private function eliminaMovimento(CompensoIstruttore $compenso): void
    {
        Movimento::query()->withoutGlobalScopes()
            ->where('associazione_id', $compenso->associazione_id)
            ->where('origine_type', $compenso->getMorphClass())
            ->where('origine_id', $compenso->getKey())
            ->get()
            ->each(fn (Movimento $movimento) => $movimento->delete());
    }
}
