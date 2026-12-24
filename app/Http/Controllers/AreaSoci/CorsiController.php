<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Socio;
use App\Services\Asd\IscrizioneCorsoOnline;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Corsi in area soci: quelli aperti, le proprie iscrizioni, l'iscrizione.
 */
class CorsiController extends Controller
{
    public function __construct(private readonly IscrizioneCorsoOnline $online) {}

    public function index(Request $request): View
    {
        $socio = $this->socio($request);

        return view('area-soci.corsi.index', [
            'corsi' => $this->online->catalogo($this->associazione($socio), sito: false)->get(),
            'mie' => $this->online->delle([$socio->id]),
        ]);
    }

    public function show(Request $request, Corso $corso): View
    {
        $socio = $this->socio($request);
        $corso = $this->aperto($socio, $corso);

        return view('area-soci.corsi.show', ['corso' => $corso, 'persone' => $socio->isAttivo() ? ['me' => $socio] : []] + $this->online->scheda($corso));
    }

    public function store(Request $request, Corso $corso): RedirectResponse
    {
        $socio = $this->socio($request);
        $iscrizione = $this->online->iscriviDa($request, $this->aperto($socio, $corso), $socio);

        return redirect()->route($iscrizione->quota_id === null ? 'area-soci.corsi' : 'area-soci.quote')->with('success', $this->online->messaggio($iscrizione));
    }

    /** Solo i corsi che il socio vede nell'elenco. */
    private function aperto(Socio $socio, Corso $corso): Corso
    {
        return $this->online->catalogo($this->associazione($socio), sito: false)->findOrFail($corso->id);
    }

    private function associazione(Socio $socio): Associazione
    {
        return $socio->associazione ?? abort(404);
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $socio;
    }
}
