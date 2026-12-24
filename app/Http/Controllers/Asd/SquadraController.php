<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Services\Asd\Convocazioni;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Squadre con atleti e staff. Permessi del modulo corsi. */
class SquadraController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly Convocazioni $convocazioni) {}

    public function index(): View
    {
        $this->authorize('viewAny', Squadra::class);

        return view('asd.squadre.index', [
            'squadre' => Squadra::query()->withCount(['membri', 'convocazioni as prossime_count' => fn ($q) => $q->where('annullata', false)->where('inizio', '>=', $this->convocazioni->adesso())])
                ->orderByDesc('attiva')->orderBy('nome')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Squadra::class);
        $squadra = Squadra::query()->create($this->valida($request) + ['associazione_id' => Squadra::currentAssociazioneId()]);

        return redirect()->route('squadre.show', $squadra)->with('success', 'Squadra creata. Ora aggiungi atleti e staff.');
    }

    public function show(Squadra $squadra): View
    {
        $this->authorize('view', $squadra);
        $membri = $this->convocazioni->membri($squadra);

        return view('asd.squadre.show', [
            'squadra' => $squadra,
            'membri' => $membri,
            'avvisi' => $membri->where('ruolo', SquadraMembro::ATLETA)->mapWithKeys(fn (SquadraMembro $m): array => [$m->socio_id => $this->convocazioni->avvisi($m->socio)]),
            'soci' => Socio::query()->whereNotIn('stato', Socio::STATI_CESSATI)->whereNotIn('id', $squadra->membri()->withoutGlobalScopes()->select('socio_id'))
                ->orderBy('cognome')->orderBy('nome')->limit(IstruttoreController::MASSIMO_SOCI)->get(['id', 'nome', 'cognome', 'numero_socio']),
            'gare' => $squadra->convocazioni()->withCount($this->convocazioni->conteggi())->orderByDesc('inizio')->paginate(20),
        ]);
    }

    public function update(Request $request, Squadra $squadra): RedirectResponse
    {
        $this->authorize('update', $squadra);
        $squadra->update($this->valida($request) + ['attiva' => $request->boolean('attiva')]);

        return redirect()->route('squadre.show', $squadra)->with('success', 'Squadra aggiornata.');
    }

    public function destroy(Squadra $squadra): RedirectResponse
    {
        $this->authorize('delete', $squadra);
        if ($squadra->convocazioni()->exists()) {
            return back()->with('error', 'La squadra ha delle convocazioni: invece di eliminarla segnala come non attiva.');
        }
        $squadra->delete();

        return redirect()->route('squadre.index')->with('success', 'Squadra eliminata.');
    }

    public function aggiungi(Request $request, Squadra $squadra): RedirectResponse
    {
        $this->authorize('update', $squadra);
        $dati = $request->validate(['socio_id' => ['required', 'uuid']] + $this->regoleMembro(), attributes: ['socio_id' => 'socio']);
        // Dentro il perimetro di sede e l'associazione di chi aggiunge
        $socio = Socio::query()->whereNotIn('stato', Socio::STATI_CESSATI)->find($dati['socio_id']);
        if ($socio === null || $squadra->membri()->withoutGlobalScopes()->where('socio_id', $socio->id)->exists()) {
            throw ValidationException::withMessages(['socio_id' => $socio === null ? 'Socio non trovato.' : 'È già nella squadra.']);
        }
        $squadra->membri()->create($dati + ['associazione_id' => $squadra->associazione_id]);

        return redirect()->route('squadre.show', $squadra)->with('success', $socio->nome_completo.' è nella squadra.');
    }

    public function modifica(Request $request, Squadra $squadra, string $membro): RedirectResponse
    {
        $this->authorize('update', $squadra);
        $squadra->membri()->findOrFail($membro)->update($request->validate($this->regoleMembro()));

        return redirect()->route('squadre.show', $squadra)->with('success', 'Modifica salvata.');
    }

    public function togli(Squadra $squadra, string $membro): RedirectResponse
    {
        $this->authorize('update', $squadra);
        $this->convocazioni->togli($squadra->membri()->findOrFail($membro));

        return redirect()->route('squadre.show', $squadra)->with('success', 'Non fa più parte della squadra.');
    }

    /** @return array<string, mixed> */
    private function valida(Request $request): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:150'],
            'disciplina' => ['nullable', 'string', 'max:100'],
            'categoria' => ['nullable', 'string', 'max:100'],
        ]);
    }

    /** @return array<string, list<mixed>> */
    private function regoleMembro(): array
    {
        return [
            'ruolo' => ['required', Rule::in(array_keys(SquadraMembro::RUOLI))],
            'maglia' => ['nullable', 'integer', 'between:0,999'],
        ];
    }
}
