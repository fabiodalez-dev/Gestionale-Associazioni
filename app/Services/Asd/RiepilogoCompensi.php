<?php

namespace App\Services\Asd;

use App\Models\CompensoIstruttore;
use App\Models\Istruttore;
use App\Settings\AsdSettings;
use Illuminate\Support\Collection;

/**
 * Riepilogo annuale dei compensi per istruttore (modalità ASD/SSD, issue
 * #83, fase 4), per ANNO SOLARE e non per stagione: le soglie fiscali
 * valgono per anno solare.
 *
 * - pagato: compensi con data di pagamento nell'anno (criterio di cassa);
 * - da pagare: compensi liquidati e non pagati con fine periodo nell'anno.
 *
 * Il confronto con le soglie configurate (AsdSettings::compensi_soglie,
 * 5.000 e 15.000 € di default) usa il pagato: "superata" oltre l'importo;
 * "vicina" quando il pagato arriva alla percentuale di avviso della soglia
 * (AsdSettings::compensi_percentuale_avviso, 80% di default) o la
 * supererebbe pagando anche i compensi in attesa.
 */
class RiepilogoCompensi
{
    public const STATO_SOTTO = 'sotto';

    public const STATO_VICINA = 'vicina';

    public const STATO_SUPERATA = 'superata';

    /**
     * @return Collection<int, array{istruttore: Istruttore, pagato: float, da_pagare: float, compensi: int<0, max>, soglie: list<array{etichetta: string, importo: float, stato: string}>}>
     */
    public function anno(string $associazioneId, int $anno, AsdSettings $impostazioni): Collection
    {
        $compensi = CompensoIstruttore::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazioneId)
            ->where(function ($q) use ($anno): void {
                $q->where(fn ($w) => $w->whereNotNull('data_pagamento')
                    ->whereDate('data_pagamento', '>=', "{$anno}-01-01")
                    ->whereDate('data_pagamento', '<=', "{$anno}-12-31"))
                    ->orWhere(fn ($w) => $w->whereNull('data_pagamento')
                        ->whereDate('periodo_al', '>=', "{$anno}-01-01")
                        ->whereDate('periodo_al', '<=', "{$anno}-12-31"));
            })
            ->get()
            ->groupBy('istruttore_id');

        if ($compensi->isEmpty()) {
            return collect();
        }

        $istruttori = Istruttore::query()->withoutGlobalScopes()->withTrashed()
            ->whereIn('id', $compensi->keys())
            ->orderBy('cognome')
            ->orderBy('nome')
            ->get();

        $percentuale = $impostazioni->compensi_percentuale_avviso;

        return $istruttori->map(function (Istruttore $istruttore) use ($compensi, $impostazioni, $percentuale): array {
            $suoi = $compensi->get($istruttore->id, collect());
            $pagato = round((float) $suoi->whereNotNull('data_pagamento')->sum(fn (CompensoIstruttore $c) => (float) $c->importo_totale), 2);
            $daPagare = round((float) $suoi->whereNull('data_pagamento')->sum(fn (CompensoIstruttore $c) => (float) $c->importo_totale), 2);

            return [
                'istruttore' => $istruttore,
                'pagato' => $pagato,
                'da_pagare' => $daPagare,
                'compensi' => $suoi->count(),
                'soglie' => array_map(fn (array $soglia) => [
                    'etichetta' => $soglia['etichetta'],
                    'importo' => $soglia['importo'],
                    'stato' => $this->stato($pagato, $daPagare, $soglia['importo'], $percentuale),
                ], $impostazioni->compensi_soglie),
            ];
        })->values();
    }

    /**
     * @param  int  $percentuale  percentuale della soglia da cui si avvisa (1-100)
     */
    public function stato(float $pagato, float $daPagare, float $soglia, int $percentuale = AsdSettings::COMPENSI_PERCENTUALE_AVVISO_DEFAULT): string
    {
        // In centesimi interi: 5000,60 × 90% in virgola mobile fa
        // 4500,5400000000009 e 4500,54 pagati risulterebbero sotto
        $pagatoCent = (int) round($pagato * 100);
        $daPagareCent = (int) round($daPagare * 100);
        $sogliaCent = (int) round($soglia * 100);

        return match (true) {
            $pagatoCent > $sogliaCent => self::STATO_SUPERATA,
            $pagatoCent * 100 >= $sogliaCent * $percentuale, $pagatoCent + $daPagareCent > $sogliaCent => self::STATO_VICINA,
            default => self::STATO_SOTTO,
        };
    }
}
