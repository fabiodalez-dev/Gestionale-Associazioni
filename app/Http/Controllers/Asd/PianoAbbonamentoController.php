<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\PianoAbbonamentoRequest;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\PianoAbbonamento;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Piani di abbonamento (modalità ASD/SSD, issue #83): listino dei corsi a
 * periodo e dei carnet. Un piano già usato non si elimina davvero: va nel
 * cestino e le iscrizioni e i carnet che lo usano restano.
 */
class PianoAbbonamentoController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', PianoAbbonamento::class);

        return view('asd.piani.index', [
            'piani' => PianoAbbonamento::query()
                ->with('corso:id,nome')
                ->orderByDesc('attivo')
                ->orderBy('tipo')
                ->orderBy('nome')
                ->get(),
            'corsi' => Corso::query()->where('stato', '!=', Corso::STATO_ARCHIVIATO)->orderBy('nome')->get(['id', 'nome']),
        ]);
    }

    public function store(PianoAbbonamentoRequest $request): RedirectResponse
    {
        $this->authorize('create', PianoAbbonamento::class);

        PianoAbbonamento::query()->create($request->dati() + [
            'associazione_id' => PianoAbbonamento::currentAssociazioneId(),
        ]);

        return back()->with('success', 'Piano aggiunto.');
    }

    public function update(PianoAbbonamentoRequest $request, PianoAbbonamento $piano): RedirectResponse
    {
        $this->authorize('update', $piano);

        $piano->update($request->dati());

        return back()->with('success', 'Piano aggiornato.');
    }

    public function destroy(PianoAbbonamento $piano): RedirectResponse
    {
        $this->authorize('delete', $piano);

        $usato = IscrizioneCorso::query()->where('piano_id', $piano->id)->exists()
            || Carnet::query()->where('piano_id', $piano->id)->exists();

        $piano->delete();

        return back()->with('success', $usato
            ? 'Piano eliminato: iscrizioni e carnet già registrati lo mantengono.'
            : 'Piano eliminato.');
    }
}
