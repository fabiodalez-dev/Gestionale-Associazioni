<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\Controller;
use App\Models\Abilitazione;
use App\Models\Corso;
use App\Models\Mansione;
use App\Models\TipoAbilitazione;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Catalogo delle abilitazioni e requisiti di mansioni e corsi. */
class TipoAbilitazioneController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', TipoAbilitazione::class);

        return view('volontari-turni.abilitazioni.tipi', [
            'tipi' => TipoAbilitazione::query()
                ->when(! $this->riservate(), fn ($q) => $q->where('riservata', false))
                ->with(['mansioni:id,nome', 'corsi:id,nome'])->withCount('abilitazioni')->orderBy('nome')->get(),
            'mansioni' => Mansione::query()->orderBy('nome')->get(['id', 'nome']),
            'corsi' => $this->corsi(),
            'riservate' => $this->riservate(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', TipoAbilitazione::class);
        $dati = $this->valida($request);
        TipoAbilitazione::query()->create($dati + ['riservata' => $request->boolean('riservata') && $this->riservate()]);

        return redirect()->route('abilitazioni.tipi')->with('success', 'Abilitazione aggiunta al catalogo.');
    }

    public function tipiche(): RedirectResponse
    {
        $this->authorize('create', TipoAbilitazione::class);
        $voci = array_filter(TipoAbilitazione::TIPICHE, fn (bool $riservata) => ! $riservata || $this->riservate());
        $associazione = TipoAbilitazione::currentAssociazioneId();
        foreach ($voci as $nome => $riservata) {
            TipoAbilitazione::query()->firstOrCreate(['associazione_id' => $associazione, 'nome' => $nome], ['riservata' => $riservata]);
        }

        return redirect()->route('abilitazioni.tipi')->with('success', 'Voci aggiunte: scegli la durata e i requisiti.');
    }

    public function update(Request $request, TipoAbilitazione $tipo): RedirectResponse
    {
        $this->authorize('update', $tipo);
        $this->controllaRiservata($tipo);
        $dati = $this->valida($request, $tipo);

        DB::transaction(function () use ($request, $tipo, $dati): void {
            TipoAbilitazione::query()->whereKey($tipo->id)->lockForUpdate()->first();
            // Da quando è usata non cambia più: i dati già registrati seguono quella regola
            if ($this->riservate() && ! $tipo->abilitazioni()->withoutGlobalScopes()->exists()) {
                $dati['riservata'] = $request->boolean('riservata');
            }
            $tipo->update($dati);
            $tipo->mansioni()->sync(Mansione::query()->whereKey($request->input('mansioni', []))->pluck('id'));
            // I corsi che la pagina non mostra restano com'erano
            $mostrati = $this->corsi()->modelKeys();
            $altri = $tipo->corsi()->withoutGlobalScopes()->whereNotIn('corsi.id', $mostrati)->pluck('corsi.id');
            $tipo->corsi()->sync($altri->merge(array_intersect($mostrati, $request->input('corsi', []))));
        });

        return redirect()->route('abilitazioni.tipi')->with('success', 'Salvata.');
    }

    public function destroy(TipoAbilitazione $tipo): RedirectResponse
    {
        $this->authorize('delete', $tipo);
        $this->controllaRiservata($tipo);
        if ($tipo->abilitazioni()->withoutGlobalScopes()->exists()) {
            throw ValidationException::withMessages(['tipo' => 'Ci sono persone con questa abilitazione: elimina prima quelle.']);
        }
        $tipo->delete();

        return redirect()->route('abilitazioni.tipi')->with('success', 'Abilitazione tolta dal catalogo.');
    }

    /** @return array{nome: string, durata_mesi: int|null} */
    private function valida(Request $request, ?TipoAbilitazione $tipo = null): array
    {
        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:150', Rule::unique('tipi_abilitazione', 'nome')->where('associazione_id', TipoAbilitazione::currentAssociazioneId())->ignore($tipo?->id)],
            'durata_mesi' => ['nullable', 'integer', 'min:1', 'max:600'],
            'mansioni' => ['array', 'max:500'],
            'mansioni.*' => ['uuid'],
            'corsi' => ['array', 'max:500'],
            'corsi.*' => ['uuid'],
        ], attributes: ['durata_mesi' => 'durata']);

        return ['nome' => $dati['nome'], 'durata_mesi' => isset($dati['durata_mesi']) ? (int) $dati['durata_mesi'] : null];
    }

    private function riservate(): bool
    {
        return Gate::allows('riservate', Abilitazione::class);
    }

    private function controllaRiservata(TipoAbilitazione $tipo): void
    {
        abort_if($tipo->riservata && ! $this->riservate(), 403);
    }

    /** @return Collection<int, Corso> */
    private function corsi(): Collection
    {
        return Gate::allows('viewAny', Corso::class)
            ? Corso::query()->where('stato', '!=', Corso::STATO_ARCHIVIATO)->orderBy('nome')->get(['id', 'nome'])
            : new Collection;
    }
}
