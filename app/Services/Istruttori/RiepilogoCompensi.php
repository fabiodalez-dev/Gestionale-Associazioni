<?php

namespace App\Services\Istruttori;

use App\Models\Istruttore;
use App\Models\OreIstruttore;
use App\Settings\CompensiIstruttoriSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Riepilogo dei compensi degli istruttori (#103): ore e compensi di ogni
 * istruttore in un periodo e totale dell'anno solare in cui il periodo
 * finisce, confrontato con le soglie dell'associazione.
 *
 * Le query passano dal global scope del tenant: il riepilogo contiene solo
 * gli istruttori dell'associazione corrente.
 */
final class RiepilogoCompensi
{
    public readonly int $anno;

    public function __construct(
        public readonly CarbonImmutable $dal,
        public readonly CarbonImmutable $al,
        private readonly CompensiIstruttoriSettings $impostazioni,
    ) {
        $this->anno = $al->year;
    }

    /**
     * Una riga per istruttore con ore nel periodo o nell'anno, per cognome e nome.
     *
     * @return Collection<int, array{istruttore: Istruttore, ore: float, compenso: float, totale_anno: float, avvisi: list<array{chiave: string, etichetta: string, importo: float, stato: string}>}>
     */
    public function righe(): Collection
    {
        $periodo = $this->totaliPerIstruttore($this->dal, $this->al);
        $anno = $this->totaliPerIstruttore(
            CarbonImmutable::create($this->anno, 1, 1),
            CarbonImmutable::create($this->anno, 12, 31),
        );

        $ids = $periodo->keys()->merge($anno->keys())->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return Istruttore::query()
            ->whereKey($ids->all())
            ->orderBy('cognome')
            ->orderBy('nome')
            ->get()
            ->map(function (Istruttore $istruttore) use ($periodo, $anno): array {
                $totaleAnno = $anno[$istruttore->id]['compenso'] ?? 0.0;

                return [
                    'istruttore' => $istruttore,
                    'ore' => $periodo[$istruttore->id]['ore'] ?? 0.0,
                    'compenso' => $periodo[$istruttore->id]['compenso'] ?? 0.0,
                    'totale_anno' => $totaleAnno,
                    'avvisi' => $this->avvisi($totaleAnno),
                ];
            })
            ->values();
    }

    /**
     * Soglie superate o vicine per un totale annuo, dalla più alta. Una
     * soglia superata nasconde gli avvisi di "vicino" per le soglie più basse.
     *
     * @return list<array{chiave: string, etichetta: string, importo: float, stato: string}>
     */
    public function avvisi(float $totaleAnno): array
    {
        $avvisi = [];
        foreach ($this->impostazioni->soglie() as $soglia) {
            if ($totaleAnno >= $soglia['importo']) {
                $avvisi[] = [...$soglia, 'stato' => 'oltre'];
                break;
            }
            if ($totaleAnno >= $soglia['importo'] * $this->impostazioni->percentuale_avviso / 100) {
                $avvisi[] = [...$soglia, 'stato' => 'vicino'];
            }
        }

        return $avvisi;
    }

    /**
     * @return Collection<string, array{ore: float, compenso: float}>
     */
    private function totaliPerIstruttore(CarbonImmutable $dal, CarbonImmutable $al): Collection
    {
        // whereDate: SQLite salva le date con l'ora (Y-m-d H:i:s)
        return OreIstruttore::query()
            ->whereDate('data', '>=', $dal->toDateString())
            ->whereDate('data', '<=', $al->toDateString())
            ->groupBy('istruttore_id')
            ->selectRaw('istruttore_id, SUM(ore) AS totale_ore, SUM(compenso) AS totale_compenso')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $riga) => [(string) $riga->istruttore_id => [
                'ore' => round((float) $riga->totale_ore, 2),
                'compenso' => round((float) $riga->totale_compenso, 2),
            ]]);
    }
}
