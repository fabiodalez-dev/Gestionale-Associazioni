<?php

namespace App\Http\Controllers\Istruttori;

use App\Http\Controllers\Controller;
use App\Http\Requests\Istruttori\IstruttoreRequest;
use App\Http\Requests\Istruttori\OreIstruttoreRequest;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\Socio;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Anagrafica degli istruttori e tecnici (#103, parte della #83): elenco,
 * scheda con il registro delle ore, creazione, modifica ed eliminazione.
 * Autorizzazione: IstruttorePolicy (permessi istruttori.*).
 */
class IstruttoreController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Istruttore::class);

        $cerca = trim((string) $request->query('cerca', ''));
        $stato = (string) $request->query('stato', 'attivi');

        $istruttori = Istruttore::query()
            ->with('socio:id,nome,cognome')
            ->when($stato === 'attivi', fn ($q) => $q->where('attivo', true))
            ->when($stato === 'non_attivi', fn ($q) => $q->where('attivo', false))
            ->when($cerca !== '', function ($q) use ($cerca) {
                foreach (preg_split('/\s+/', $cerca) ?: [] as $token) {
                    $q->where(function ($w) use ($token) {
                        $w->where('nome', 'like', "%{$token}%")
                            ->orWhere('cognome', 'like', "%{$token}%")
                            ->orWhere('disciplina', 'like', "%{$token}%")
                            ->orWhere('qualifica', 'like', "%{$token}%");
                    });
                }
            })
            ->orderBy('cognome')
            ->orderBy('nome')
            ->paginate(25)
            ->withQueryString();

        return view('istruttori.index', [
            'istruttori' => $istruttori,
            'cerca' => $cerca,
            'stato' => $stato,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Istruttore::class);

        return view('istruttori.create', ['istruttore' => new Istruttore(['attivo' => true])]);
    }

    public function store(IstruttoreRequest $request): RedirectResponse
    {
        $this->authorize('create', Istruttore::class);

        $istruttore = Istruttore::create($request->datiIstruttore());

        return redirect()
            ->route('istruttori.show', $istruttore)
            ->with('success', 'Istruttore creato.');
    }

    public function show(Request $request, Istruttore $istruttore): View
    {
        $this->authorize('view', $istruttore);

        // Stesso intervallo accettato da OreIstruttoreRequest per la data
        $anno = (int) $request->query('anno', (string) now()->year);
        if ($anno < OreIstruttoreRequest::PRIMO_ANNO || $anno > OreIstruttoreRequest::ultimoAnno()) {
            $anno = now()->year;
        }

        $ore = $istruttore->ore()
            ->with('evento:id,titolo,data_evento')
            ->whereDate('data', '>=', "{$anno}-01-01")
            ->whereDate('data', '<=', "{$anno}-12-31")
            ->orderByDesc('data')
            ->orderByDesc('created_at')
            ->get();

        return view('istruttori.show', [
            'istruttore' => $istruttore->load('socio'),
            'ore' => $ore,
            'anno' => $anno,
            'totaleOre' => round((float) $ore->sum(fn ($r) => (float) $r->ore), 2),
            'totaleCompenso' => round((float) $ore->sum(fn ($r) => (float) $r->compenso), 2),
            'eventi' => $this->eventiRecenti(),
        ]);
    }

    public function edit(Istruttore $istruttore): View
    {
        $this->authorize('update', $istruttore);

        return view('istruttori.edit', ['istruttore' => $istruttore->load('socio:id,nome,cognome')]);
    }

    public function update(IstruttoreRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('update', $istruttore);

        $istruttore->update($request->datiIstruttore());

        return redirect()
            ->route('istruttori.show', $istruttore)
            ->with('success', 'Istruttore aggiornato.');
    }

    public function destroy(Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('delete', $istruttore);

        // Le ore registrate sono la base dei compensi: chi le ha non si
        // elimina, si disattiva. Controllo ed eliminazione avvengono con la
        // riga dell'istruttore bloccata, come la registrazione delle ore
        // (OreIstruttoreController::store): una riga inserita nel frattempo
        // non sparisce con la cascata.
        $eliminato = DB::transaction(function () use ($istruttore) {
            $bloccato = Istruttore::query()->whereKey($istruttore->getKey())->lockForUpdate()->first();
            if ($bloccato === null) {
                return true;
            }
            if ($bloccato->ore()->exists()) {
                return false;
            }

            return (bool) $bloccato->delete();
        });

        if (! $eliminato) {
            return redirect()
                ->route('istruttori.show', $istruttore)
                ->with('error', 'L\'istruttore ha ore registrate: disattivalo invece di eliminarlo, oppure elimina prima le sue ore.');
        }

        return redirect()
            ->route('istruttori.index')
            ->with('success', 'Istruttore eliminato.');
    }

    /**
     * Ricerca dei soci attivi da collegare a un istruttore: separata da
     * soci.search, così basta il permesso sugli istruttori.
     */
    public function cercaSoci(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->can('create', Istruttore::class) || $request->user()?->can('istruttori.update'),
            403,
        );

        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json([]);
        }

        $query = Socio::query()->where('stato', Socio::STATO_ATTIVO);
        foreach (preg_split('/\s+/', $q) ?: [] as $token) {
            $query->where(function ($w) use ($token) {
                $w->where('nome', 'like', "%{$token}%")
                    ->orWhere('cognome', 'like', "%{$token}%");
            });
        }

        return response()->json(
            $query->orderBy('cognome')->orderBy('nome')->limit(20)->get(['id', 'nome', 'cognome'])
                ->map(fn (Socio $s) => ['id' => $s->id, 'nome_completo' => trim($s->cognome.' '.$s->nome)])
        );
    }

    /**
     * Eventi da collegare a una riga del registro: ultimo anno e prossimi tre mesi.
     *
     * @return Collection<int, Evento>
     */
    private function eventiRecenti(): Collection
    {
        return Evento::query()
            ->where('data_evento', '>=', now()->subYear())
            ->where('data_evento', '<=', now()->addMonths(3))
            ->orderByDesc('data_evento')
            ->limit(300)
            ->get(['id', 'titolo', 'data_evento']);
    }
}
