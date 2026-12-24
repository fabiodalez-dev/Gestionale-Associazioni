<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Services\Prenotazioni\BigliettoService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrenotazioniController extends Controller
{
    public function index(Request $request): View
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return view('area-soci.prenotazioni', [
            'prenotazioni' => Prenotazione::query()->delSocio($socio)->with(['evento', 'pagamenti'])->latest()->paginate(15),
        ]);
    }

    public function biglietto(Request $request, string $prenotazione, BigliettoService $biglietti): Response
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');
        $record = Prenotazione::query()->delSocio($socio)
            ->where('stato', Prenotazione::STATO_CONFERMATA)->findOrFail($prenotazione);

        return $biglietti->pdfResponse($record);
    }
}
