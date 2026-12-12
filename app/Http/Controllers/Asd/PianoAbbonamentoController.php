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
use Illuminate\Validation\ValidationException;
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
                // Anche i corsi eliminati: il piano resta legato a quel corso
                ->with(['corso' => fn ($q) => $q->withTrashed()->select('id', 'nome', 'stato', 'deleted_at')])
                ->orderByDesc('attivo')
                ->orderBy('tipo')
                ->orderBy('nome')
                ->get(),
            // Per i nuovi piani: i corsi non archiviati. Il form di modifica
            // aggiunge il corso già collegato, anche archiviato o eliminato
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

        $dati = $request->dati();

        // Il tipo decide come il piano copre le lezioni (abbonamento o
        // ingressi): cambiarlo su un piano già usato cambierebbe la copertura
        // di iscrizioni e carnet registrati. Si crea un piano nuovo
        if ($dati['tipo'] !== $piano->tipo && $this->usato($piano)) {
            throw ValidationException::withMessages([
                'tipo' => 'Il piano ha già iscrizioni o carnet: il tipo non si cambia. Crea un nuovo piano.',
            ]);
        }

        $piano->update($dati);

        return back()->with('success', 'Piano aggiornato.');
    }

    public function destroy(PianoAbbonamento $piano): RedirectResponse
    {
        $this->authorize('delete', $piano);

        $usato = $this->usato($piano);

        $piano->delete();

        return back()->with('success', $usato
            ? 'Piano eliminato: iscrizioni e carnet già registrati lo mantengono.'
            : 'Piano eliminato.');
    }

    private function usato(PianoAbbonamento $piano): bool
    {
        return IscrizioneCorso::query()->withoutGlobalScopes()->where('piano_id', $piano->id)->exists()
            || Carnet::query()->withoutGlobalScopes()->where('piano_id', $piano->id)->exists();
    }
}
