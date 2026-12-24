<?php

namespace App\Services\Asd;

use App\Models\CompensoIstruttore;
use App\Models\Istruttore;
use App\Models\RimborsoSpese;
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
 * Nel confronto con le soglie contano anche i rimborsi forfettari ricevuti da
 * volontario sportivo (art. 29 c. 2 D.Lgs. 36/2021).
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
     * @return Collection<int, array{istruttore: Istruttore, pagato: float, da_pagare: float, rimborsi: float, compensi: int, soglie: list<array{etichetta: string, importo: float, stato: string}>}>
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
        $rimborsi = $this->rimborsi($associazioneId, $anno);

        return $istruttori->map(function (Istruttore $istruttore) use ($compensi, $impostazioni, $percentuale, $rimborsi): array {
            $suoi = $compensi->get($istruttore->id, collect());
            $pagato = round((float) $suoi->whereNotNull('data_pagamento')->sum(fn (CompensoIstruttore $c) => (float) $c->importo_totale), 2);
            $daPagare = round((float) $suoi->whereNull('data_pagamento')->sum(fn (CompensoIstruttore $c) => (float) $c->importo_totale), 2);

            // Chi ha fatto il volontario in un altro periodo dell'anno: stesso socio o stesso codice fiscale
            $suoiRimborsi = $rimborsi->filter(fn (RimborsoSpese $r) => $r->socio_id === $istruttore->socio_id
                || (filled($istruttore->codice_fiscale) && strcasecmp((string) $r->socio?->codice_fiscale, $istruttore->codice_fiscale) === 0));
            $rimborsati = round((float) $suoiRimborsi->where('stato', RimborsoSpese::STATO_PAGATO)->sum(fn (RimborsoSpese $r) => (float) $r->totale), 2);
            $daRimborsare = round((float) $suoiRimborsi->where('stato', RimborsoSpese::STATO_APPROVATO)->sum(fn (RimborsoSpese $r) => (float) $r->totale), 2);

            return [
                'istruttore' => $istruttore,
                'pagato' => $pagato,
                'da_pagare' => $daPagare,
                'rimborsi' => $rimborsati,
                'compensi' => $suoi->count(),
                'soglie' => array_map(fn (array $soglia) => [
                    'etichetta' => $soglia['etichetta'],
                    'importo' => $soglia['importo'],
                    'stato' => $this->stato($pagato + $rimborsati, $daPagare + $daRimborsare, $soglia['importo'], $percentuale),
                ], $impostazioni->attiva ? $impostazioni->compensi_soglie : []),
            ];
        })->values();
    }

    /**
     * Rimborsi forfettari pagati nell'anno, o approvati e ancora da pagare.
     *
     * @return Collection<int, RimborsoSpese>
     */
    private function rimborsi(string $associazioneId, int $anno): Collection
    {
        return RimborsoSpese::query()->withoutGlobalScopes()->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('associazione_id', $associazioneId)->where('tipo', RimborsoSpese::TIPO_FORFETTARIO)
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('stato', RimborsoSpese::STATO_PAGATO)->whereDate('pagato_il', '>=', "{$anno}-01-01")->whereDate('pagato_il', '<=', "{$anno}-12-31"))
                ->orWhere(fn ($w) => $w->where('stato', RimborsoSpese::STATO_APPROVATO)->whereDate('data_manifestazione', '>=', "{$anno}-01-01")->whereDate('data_manifestazione', '<=', "{$anno}-12-31")))
            ->get()->toBase();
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
