<?php

namespace App\Services\Adempimenti;

use App\Models\Bando;
use App\Models\Movimento;
use App\Models\SpesaBando;
use App\Models\SpesaCinquePerMille;
use App\Services\VolontariTurni\ValoreVolontariato;
use App\Support\ScorporoIva;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spese di un bando per voce, a confronto con il preventivo approvato. Uno
 * stesso movimento non si rendiconta due volte, né su un altro bando né sul
 * cinque per mille. Somme in centesimi interi.
 */
class RendicontoBando
{
    public function __construct(private readonly ValoreVolontariato $volontariato) {}

    /**
     * Ore dei volontari sul progetto del bando nel periodo ammesso, per i
     * bandi che accettano il cofinanziamento in natura. 'senza_tariffa' sono
     * ore in più, ancora senza valore. Null se manca un dato o non ci sono ore.
     *
     * @return array{ore: float, valore: float, senza_tariffa: float}|null
     */
    public function volontariato(Bando $bando): ?array
    {
        if ($bando->progetto_id === null || $bando->spese_dal === null || $bando->spese_al === null) {
            return null;
        }
        $totali = $this->volontariato->totali($bando->spese_dal->toDateString(), $bando->spese_al->toDateString(), $bando->progetto_id);

        return $totali['ore'] > 0 ? ['ore' => round($totali['ore'] - $totali['senza_tariffa'], 2), 'valore' => $totali['valore'], 'senza_tariffa' => $totali['senza_tariffa']] : null;
    }

    /**
     * @return list<array{voce: string, previsto: float, speso: float}>
     */
    public function voci(Bando $bando): array
    {
        $speso = [];
        foreach ($bando->spese()->get() as $spesa) {
            $speso[$spesa->voce] = ($speso[$spesa->voce] ?? 0) + ScorporoIva::inCentesimi($spesa->importo);
        }

        $righe = [];
        foreach ($bando->voci ?? [] as $voce) {
            $righe[] = ['voce' => (string) $voce['nome'], 'previsto' => (float) $voce['importo'], 'speso' => ($speso[$voce['nome']] ?? 0) / 100.0];
            unset($speso[$voce['nome']]);
        }
        // Voci tolte dal preventivo dopo l'imputazione
        foreach ($speso as $nome => $centesimi) {
            $righe[] = ['voce' => (string) $nome, 'previsto' => 0.0, 'speso' => $centesimi / 100.0];
        }

        return $righe;
    }

    /**
     * Uscite del periodo ammesso con qualcosa ancora da rendicontare.
     *
     * @return Collection<int, array{movimento: Movimento, residuo: float}>
     */
    public function candidati(Bando $bando): Collection
    {
        if ($bando->spese_dal === null || $bando->spese_al === null) {
            return collect();
        }

        $movimenti = Movimento::query()->uscite()->delPeriodo($bando->spese_dal, $bando->spese_al)->orderBy('data')->get();
        // Una somma per tabella, non una per movimento
        $somme = fn (Builder $spese) => $spese->whereIn('movimento_id', $movimenti->modelKeys())
            ->groupBy('movimento_id')->selectRaw('movimento_id, SUM(importo) as totale')->pluck('totale', 'movimento_id');
        [$bandi, $cinquePerMille] = [$somme(SpesaBando::query()), $somme(SpesaCinquePerMille::query())];

        return $movimenti
            ->map(fn (Movimento $m) => ['movimento' => $m, 'residuo' => self::residuo($m, ScorporoIva::inCentesimi($bandi[$m->id] ?? 0) + ScorporoIva::inCentesimi($cinquePerMille[$m->id] ?? 0)) / 100.0])
            ->where('residuo', '>', 0)
            ->values();
    }

    /**
     * La prima nota o il periodo del bando possono cambiare dopo
     * l'imputazione: ogni spesa si ricontrolla.
     *
     * @return list<string>
     */
    public function avvisi(Bando $bando): array
    {
        $avvisi = [];
        foreach ($bando->spese()->with('movimento')->get() as $spesa) {
            $movimento = $spesa->movimento;
            $problema = match (true) {
                $movimento === null => 'non è più in prima nota',
                $movimento->tipo !== Movimento::TIPO_USCITA => 'non è più un\'uscita',
                $bando->spese_dal === null || $bando->spese_al === null || ! $movimento->data->betweenIncluded($bando->spese_dal, $bando->spese_al) => 'la data è fuori dal periodo ammesso',
                self::residuo($movimento) < 0 => 'è rendicontata per più del suo importo',
                default => null,
            };
            if ($problema !== null) {
                $avvisi[] = 'Spesa da rivedere, '.($movimento->descrizione ?? 'movimento eliminato').': '.$problema.'.';
            }
        }

        return $avvisi;
    }

    /**
     * @throws ValidationException
     */
    public function imputa(Bando $bando, string $movimentoId, string $voce, ?string $importo): void
    {
        DB::transaction(function () use ($bando, $movimentoId, $voce, $importo): void {
            // Il blocco evita che due imputazioni insieme superino l'importo
            $movimento = Movimento::query()->lockForUpdate()->find($movimentoId);
            if ($movimento === null || $movimento->tipo !== Movimento::TIPO_USCITA) {
                throw ValidationException::withMessages(['movimento_id' => 'Scegli un\'uscita di prima nota.']);
            }
            if ($bando->spese_dal === null || $bando->spese_al === null || ! $movimento->data->betweenIncluded($bando->spese_dal, $bando->spese_al)) {
                throw ValidationException::withMessages(['movimento_id' => 'La data è fuori dal periodo ammesso dal bando.']);
            }
            $residuo = self::residuo($movimento);
            $centesimi = filled($importo) ? ScorporoIva::inCentesimi($importo) : $residuo;
            if ($centesimi <= 0 || $centesimi > $residuo) {
                throw ValidationException::withMessages(['importo' => 'Di questo movimento si possono ancora rendicontare '.number_format(max(0, $residuo) / 100, 2, ',', '.').' €.']);
            }

            $bando->spese()->create(['associazione_id' => $bando->associazione_id, 'movimento_id' => $movimento->id, 'voce' => $voce, 'importo' => $centesimi / 100]);
        });
    }

    /** Centesimi ancora rendicontabili: l'IVA detraibile si recupera, quindi non è una spesa. */
    private static function residuo(Movimento $movimento, ?int $imputato = null): int
    {
        return ScorporoIva::inCentesimi($movimento->importo)
            - ScorporoIva::inCentesimi($movimento->imposta_detraibile)
            - ($imputato ?? ScorporoIva::inCentesimi((string) SpesaBando::query()->where('movimento_id', $movimento->id)->sum('importo'))
                + ScorporoIva::inCentesimi((string) SpesaCinquePerMille::query()->where('movimento_id', $movimento->id)->sum('importo')));
    }
}
