<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Movimento;
use App\Services\Economia\RiepilogoIva;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Riepilogo IVA della prima nota (modalità ASD/SSD, issue #83): periodo a
 * scelta (predefinito l'anno in corso), saldo per mese o trimestre e
 * imponibile e imposta per aliquota. Permessi della prima nota.
 */
class RiepilogoIvaController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Movimento::class);

        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));
        $riepilogo = $this->riepilogo($request);
        $per = $request->query('per') === RiepilogoIva::PER_MESE ? RiepilogoIva::PER_MESE : RiepilogoIva::PER_TRIMESTRE;

        return view('economia.riepilogo-iva.index', [
            'riepilogo' => $riepilogo,
            'ivaApplicabile' => $associazione->ivaApplicabile(),
            'per' => $per,
            'saldo' => $riepilogo->saldo(),
            'perPeriodo' => $riepilogo->perPeriodo($per),
            'perAliquota' => collect($riepilogo->perAliquota()),
            'senzaIva' => $riepilogo->commercialiSenzaIva(),
        ]);
    }

    private function riepilogo(Request $request): RiepilogoIva
    {
        $data = function (mixed $valore): ?CarbonImmutable {
            if (! is_string($valore) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valore) !== 1) {
                return null;
            }

            try {
                $data = CarbonImmutable::createFromFormat('!Y-m-d', $valore);
            } catch (\Throwable) {
                return null;
            }

            // Scarta le date che Carbon "aggiusta", come il 2026-02-30
            return $data !== null && $data->format('Y-m-d') === $valore ? $data : null;
        };

        $dal = $data($request->query('dal')) ?? CarbonImmutable::today()->startOfYear();
        $al = $data($request->query('al')) ?? CarbonImmutable::today()->endOfYear()->startOfDay();

        // Periodo rovesciato o oltre cinque anni: l'anno in corso
        if ($al->lt($dal) || $dal->diffInYears($al) > 5) {
            [$dal, $al] = [CarbonImmutable::today()->startOfYear(), CarbonImmutable::today()->endOfYear()->startOfDay()];
        }

        return new RiepilogoIva($dal, $al);
    }
}
