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
 * vuote di default) usa il pagato: "superata" oltre l'importo; "vicina"
 * quando il pagato arriva all'80% della soglia o la supererebbe pagando
 * anche i compensi in attesa.
 */
class RiepilogoCompensi
{
    public const STATO_SOTTO = 'sotto';

    public const STATO_VICINA = 'vicina';

    public const STATO_SUPERATA = 'superata';

    /** Frazione della soglia oltre la quale si avvisa. */
    public const QUOTA_AVVISO = 0.8;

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

        return $istruttori->map(function (Istruttore $istruttore) use ($compensi, $impostazioni): array {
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
                    'stato' => $this->stato($pagato, $daPagare, $soglia['importo']),
                ], $impostazioni->compensi_soglie),
            ];
        })->values();
    }

    public function stato(float $pagato, float $daPagare, float $soglia): string
    {
        return match (true) {
            $pagato > $soglia => self::STATO_SUPERATA,
            $pagato >= $soglia * self::QUOTA_AVVISO, $pagato + $daPagare > $soglia => self::STATO_VICINA,
            default => self::STATO_SOTTO,
        };
    }
}
