<?php

namespace App\Services\Dashboard;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\CarnetSettings;
use Illuminate\Support\Collection;

/**
 * Riquadro della bacheca con i carnet in esaurimento (#102, soglie
 * configurabili dalla #115): pochi ingressi rimasti, oppure in scadenza con
 * ingressi ancora da usare. Chi ha già un carnet nuovo non compare
 * (Carnet::scopeInEsaurimento).
 *
 * Solo in vista tenant, per chi vede i carnet (CarnetPolicy::viewAny), e
 * solo se c'è qualcosa da segnalare.
 */
class CarnetDashboard
{
    /** Righe mostrate nel riquadro; il resto è nel conteggio. */
    private const RIGHE = 8;

    /**
     * Dati del riquadro, null se non va mostrato.
     *
     * @return array{elenco: Collection<int, array{carnet: Carnet, rimasti: int, pochi_ingressi: bool, scade_presto: bool}>, altri: int, soglie: CarnetSettings}|null
     */
    public function calcola(Utente $utente): ?array
    {
        $tenantId = Carnet::currentAssociazioneId();
        if ($tenantId === null || ! $utente->can('viewAny', Carnet::class)) {
            return null;
        }

        $associazione = Associazione::query()->find($tenantId);
        if ($associazione === null) {
            return null;
        }

        $soglie = $associazione->carnet();
        $query = Carnet::query()
            ->inEsaurimento($soglie)
            ->whereHas('socio', fn ($q) => $q->where('stato', Socio::STATO_ATTIVO));

        // Prima i carnet che scadono entro la finestra con ingressi ancora da usare,
        // dal più vicino alla scadenza: sono quelli in cui si perdono ingressi e non
        // devono finire fuori dalle prime righe. Poi i più vicini all'esaurimento.
        $scadePresto = $soglie->giorni_scadenza > 0
            ? 'carnet.data_scadenza IS NOT NULL AND DATE(carnet.data_scadenza) <= ? AND carnet.ingressi_usati < carnet.ingressi_totali'
            : '1 = 0';
        $vincoli = $soglie->giorni_scadenza > 0 ? [now()->addDays($soglie->giorni_scadenza)->toDateString()] : [];

        $carnet = (clone $query)
            ->with('socio:id,associazione_id,nome,cognome')
            ->orderByRaw("CASE WHEN {$scadePresto} THEN 0 ELSE 1 END", $vincoli)
            ->orderByRaw("CASE WHEN {$scadePresto} THEN carnet.data_scadenza END", $vincoli)
            ->orderByRaw('carnet.ingressi_totali - carnet.ingressi_usati')
            ->orderByRaw('CASE WHEN carnet.data_scadenza IS NULL THEN 1 ELSE 0 END')
            ->orderBy('carnet.data_scadenza')
            ->orderBy('carnet.id')
            ->limit(self::RIGHE)
            ->get();

        if ($carnet->isEmpty()) {
            return null;
        }

        $totale = $carnet->count() < self::RIGHE ? $carnet->count() : $query->count();

        return [
            'elenco' => $carnet->map(fn (Carnet $c) => [
                'carnet' => $c,
                'rimasti' => $c->ingressiRimasti(),
                'pochi_ingressi' => $soglie->pochiIngressi($c),
                'scade_presto' => $soglie->scadePresto($c),
            ])->values(),
            'altri' => max(0, $totale - self::RIGHE),
            'soglie' => $soglie,
        ];
    }
}
