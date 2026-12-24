<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Socio;
use App\Models\Squadra;
use App\Services\Asd\Convocazioni;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** Convocazioni in area soci: l'atleta risponde, lo staff della squadra convoca. */
class SquadreController extends Controller
{
    public function __construct(private readonly Convocazioni $convocazioni) {}

    public function index(Request $request): View
    {
        $socio = $this->socio($request);
        abort_unless($socio->associazione?->asd()->attiva ?? false, 404);

        return view('area-soci.squadre.index', [
            'convocati' => $this->convocazioni->delSocio($socio),
            'squadre' => $this->convocazioni->seguite($socio),
            'puoRispondere' => $this->convocazioni->puoRispondere($socio),
            'servizio' => $this->convocazioni,
        ]);
    }

    public function rispondi(Request $request, string $convocato): RedirectResponse
    {
        $socio = $this->socio($request);
        $riga = $this->convocazioni->delSocio($socio)->firstWhere('id', $convocato);
        abort_unless($riga instanceof Convocato && $this->convocazioni->puoRispondere($socio), 404);
        $this->convocazioni->rispondi($request, $riga, $socio->nome_completo);

        return redirect()->route('area-soci.squadre')->with('success', 'Risposta mandata.');
    }

    public function show(Request $request, Squadra $squadra): View
    {
        $this->seguita($request, $squadra->id);

        return view('area-soci.squadre.show', ['squadra' => $squadra, 'gare' => $this->convocazioni->recenti($squadra)] + $this->convocazioni->atleti($squadra));
    }

    public function store(Request $request, Squadra $squadra): RedirectResponse
    {
        $this->seguita($request, $squadra->id);

        return $this->torna($this->convocazioni->convoca($request, $squadra, $this->socio($request)->nome_completo), 'Convocazione mandata.');
    }

    public function convocazione(Request $request, Convocazione $convocazione): View
    {
        $this->gara($request, $convocazione);

        return view('area-soci.squadre.convocazione', $this->convocazioni->pagina($convocazione) + ['modifica' => true]);
    }

    public function update(Request $request, Convocazione $convocazione): RedirectResponse
    {
        $this->gara($request, $convocazione);
        $this->convocazioni->aggiorna($request, $convocazione);

        return $this->torna($convocazione, 'Convocazione aggiornata.');
    }

    public function annulla(Request $request, Convocazione $convocazione): RedirectResponse
    {
        $this->gara($request, $convocazione);
        $this->convocazioni->annulla($convocazione);

        return $this->torna($convocazione, 'Convocazione annullata. Abbiamo avvisato i convocati.');
    }

    public function risultato(Request $request, Convocazione $convocazione): RedirectResponse
    {
        $this->gara($request, $convocazione);
        $this->convocazioni->risultato($request, $convocazione);

        return $this->torna($convocazione, 'Risultato salvato.');
    }

    public function risposta(Request $request, Convocazione $convocazione, string $convocato): RedirectResponse
    {
        $this->gara($request, $convocazione);
        $this->convocazioni->rispondi($request, $convocazione->convocati()->findOrFail($convocato), $this->socio($request)->nome_completo);

        return $this->torna($convocazione, 'Risposta segnata.');
    }

    public function distinta(Request $request, Convocazione $convocazione): Response
    {
        $this->gara($request, $convocazione);

        return $this->convocazioni->distinta($convocazione);
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $socio;
    }

    /** Solo lo staff della squadra, finché la squadra è attiva. */
    private function seguita(Request $request, string $squadra): void
    {
        abort_unless($this->convocazioni->seguite($this->socio($request))->contains('id', $squadra), 404);
    }

    private function gara(Request $request, Convocazione $convocazione): void
    {
        $this->seguita($request, $convocazione->squadra_id);
        abort_unless($this->convocazioni->visibileAlloStaff($convocazione), 404);
    }

    private function torna(Convocazione $convocazione, string $messaggio): RedirectResponse
    {
        return redirect()->route('area-soci.convocazioni.show', $convocazione)->with('success', $messaggio);
    }
}
