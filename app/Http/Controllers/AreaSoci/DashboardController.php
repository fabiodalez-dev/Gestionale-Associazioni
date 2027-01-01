<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\AreaSoci\TesseraQrService;
use App\Services\AreaSoci\VistaSemplice;
use App\Services\Privacy\PreseVisione;
use App\Support\OraItaliana;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Dashboard del socio: prossima quota da pagare, tessera attiva con QR,
     * prossimi eventi a cui è iscritto (miglioramento rispetto al placeholder legacy).
     */
    public function index(Request $request, PreseVisione $prese, VistaSemplice $vista): View
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        // Come il legacy: solo quote non pagate CON scadenza futura (le già scadute non appaiono qui)
        $prossimaQuota = $socio->quote()
            ->whereNull('data_pagamento')
            ->whereDate('data_scadenza', '>=', OraItaliana::oggi())
            ->orderBy('data_scadenza')
            ->first();

        $tessera = $socio->tessere()
            ->where('stato', Tessera::STATO_ATTIVA)
            ->orderByDesc('anno_validita')
            ->first();

        $prossimiEventi = $socio->eventi()
            ->where('data_evento', '>=', OraItaliana::adesso())
            ->orderBy('data_evento')
            ->limit(5)
            ->get();

        // Carnet con ingressi ancora da usare (corsi accesi)
        $carnet = Associazione::query()->find($socio->associazione_id)?->corsi() !== null
            ? $socio->carnet()->withoutGlobalScopes()->utilizzabili()
                ->with('corso:id,nome')
                ->orderByRaw('CASE WHEN data_scadenza IS NULL THEN 1 ELSE 0 END')
                ->orderBy('data_scadenza')
                ->get()
            : collect();

        return view('area-soci.dashboard', [
            'socio' => $socio,
            'prossimaQuota' => $prossimaQuota,
            'tessera' => $tessera,
            'tesseraQr' => $tessera !== null ? TesseraQrService::svgDataUri($tessera) : null,
            'prossimiEventi' => $prossimiEventi,
            'carnet' => $carnet,
            'daLeggere' => $prese->daGuardare($socio) > 0 ? [['nome' => null, 'url' => route('area-soci.documenti')]] : [],
            'pulsanti' => $vista->pulsanti($socio),
            'daPagare' => (float) $socio->quote()->whereNull('data_pagamento')->sum('importo'),
        ]);
    }
}
