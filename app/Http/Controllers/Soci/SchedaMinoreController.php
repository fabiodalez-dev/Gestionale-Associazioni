<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\SchedeMinori;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Scheda riservata del minore nel gestionale, con il permesso minori.salute. */
class SchedaMinoreController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly SchedeMinori $schede) {}

    public function show(Request $request, Socio $socio): View
    {
        $this->authorize('leggiSchedaMinore', $socio);
        abort_unless($this->schede->raggiungibile($socio), 404);
        $scheda = $this->schede->scheda($socio);
        if ($scheda !== null) {
            $this->schede->annotaAccesso($socio, $this->utente($request));
        }

        return view('soci.scheda-minore', [
            'socio' => $socio,
            'scheda' => $scheda,
            'attiva' => $this->schede->attive($socio->associazione),
            'daRinnovare' => $scheda !== null && $this->schede->daRinnovare($scheda),
            'ritiro' => $this->schede->ritiro($socio, $scheda),
            'movimenti' => $this->schede->movimenti($socio),
        ]);
    }

    public function movimento(Request $request, Socio $socio): RedirectResponse
    {
        $this->authorize('leggiSchedaMinore', $socio);
        abort_unless($this->schede->attive($socio->associazione) && $socio->isMinorenne(), 404);
        $this->schede->registra($request, $socio, $this->utente($request)->nome);

        return back()->with('success', 'Registrato.');
    }

    public function destroy(Socio $socio): RedirectResponse
    {
        $this->authorize('leggiSchedaMinore', $socio);
        $this->schede->elimina($socio);

        return redirect()->route('soci.show', $socio)->with('success', 'Scheda del minore cancellata.');
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }
}
