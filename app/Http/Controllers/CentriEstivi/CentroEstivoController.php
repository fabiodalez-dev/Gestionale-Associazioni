<?php

namespace App\Http\Controllers\CentriEstivi;

use App\Http\Controllers\Controller;
use App\Http\Requests\CentriEstivi\CentroEstivoRequest;
use App\Models\CentroEstivo;
use App\Models\IscrizioneCentroEstivo;
use App\Models\Socio;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Centri estivi (#112, parte della #83): elenco, scheda con periodi, servizi
 * e iscrizioni, creazione, modifica ed eliminazione.
 * Autorizzazione: CentroEstivoPolicy (permessi centri_estivi.*).
 */
class CentroEstivoController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', CentroEstivo::class);

        $stato = (string) $request->query('stato', 'attivi');

        $centri = CentroEstivo::query()
            ->withCount('periodi')
            ->withCount(['iscrizioni as iscrizioni_attive_count' => fn ($q) => $q->withoutGlobalScope('sede')->where('stato', IscrizioneCentroEstivo::STATO_ATTIVA)])
            ->withMin('periodi', 'data_inizio')
            ->withMax('periodi', 'data_fine')
            ->when($stato === 'attivi', fn ($q) => $q->where('attivo', true))
            ->when($stato === 'non_attivi', fn ($q) => $q->where('attivo', false))
            ->orderByDesc('anno')
            ->orderBy('nome')
            ->paginate(25)
            ->withQueryString();

        return view('centri-estivi.index', ['centri' => $centri, 'stato' => $stato]);
    }

    public function create(): View
    {
        $this->authorize('create', CentroEstivo::class);

        return view('centri-estivi.create', ['centro' => new CentroEstivo(['anno' => now()->year, 'attivo' => true])]);
    }

    public function store(CentroEstivoRequest $request): RedirectResponse
    {
        $this->authorize('create', CentroEstivo::class);

        $centro = CentroEstivo::create($request->datiCentro());

        return redirect()
            ->route('centri-estivi.show', $centro)
            ->with('success', 'Centro estivo creato: aggiungi i periodi e i servizi.');
    }

    public function show(Request $request, CentroEstivo $centro): View
    {
        $this->authorize('view', $centro);

        $mostraAnnullate = $request->boolean('annullate');

        $centro->load(['periodi', 'servizi']);
        $occupati = DB::table('iscrizioni_centri_estivi_periodi')
            ->join('iscrizioni_centri_estivi', 'iscrizioni_centri_estivi.id', '=', 'iscrizioni_centri_estivi_periodi.iscrizione_id')
            ->where('iscrizioni_centri_estivi.centro_estivo_id', $centro->id)
            ->where('iscrizioni_centri_estivi.stato', IscrizioneCentroEstivo::STATO_ATTIVA)
            ->groupBy('iscrizioni_centri_estivi_periodi.periodo_id')
            ->selectRaw('iscrizioni_centri_estivi_periodi.periodo_id, COUNT(*) as totale')
            ->pluck('totale', 'periodo_id');
        $usati = [
            'periodi' => DB::table('iscrizioni_centri_estivi_periodi')->whereIn('periodo_id', $centro->periodi->modelKeys())->distinct()->pluck('periodo_id')->flip(),
            'servizi' => DB::table('iscrizioni_centri_estivi_servizi')->whereIn('servizio_id', $centro->servizi->modelKeys())->distinct()->pluck('servizio_id')->flip(),
        ];

        $iscrizioni = $centro->iscrizioni()
            ->with(['socio' => fn ($q) => $q->withTrashed(), 'periodi', 'servizi', 'quota'])
            ->when(! $mostraAnnullate, fn ($q) => $q->where('stato', IscrizioneCentroEstivo::STATO_ATTIVA))
            ->get()
            ->sortBy(fn (IscrizioneCentroEstivo $i) => mb_strtolower(($i->socio->cognome ?? '').' '.($i->socio->nome ?? '')))
            ->values();

        return view('centri-estivi.show', [
            'centro' => $centro,
            'occupati' => $occupati,
            'usati' => $usati,
            'iscrizioni' => $iscrizioni,
            'mostraAnnullate' => $mostraAnnullate,
        ]);
    }

    public function edit(CentroEstivo $centro): View
    {
        $this->authorize('update', $centro);

        return view('centri-estivi.edit', ['centro' => $centro]);
    }

    public function update(CentroEstivoRequest $request, CentroEstivo $centro): RedirectResponse
    {
        $this->authorize('update', $centro);

        $centro->update($request->datiCentro());

        return redirect()
            ->route('centri-estivi.show', $centro)
            ->with('success', 'Centro estivo aggiornato.');
    }

    public function destroy(CentroEstivo $centro): RedirectResponse
    {
        $this->authorize('delete', $centro);

        // Le iscrizioni, anche annullate, sono lo storico delle quote: chi le
        // ha non si elimina, si disattiva. Controllo ed eliminazione con la
        // riga del centro bloccata, come le iscrizioni (IscrizioniCentroEstivo)
        $eliminato = DB::transaction(function () use ($centro): bool {
            $bloccato = CentroEstivo::query()->whereKey($centro->getKey())->lockForUpdate()->first();
            if ($bloccato === null) {
                return true;
            }
            if ($bloccato->iscrizioni()->withoutGlobalScope('sede')->exists()) {
                return false;
            }

            return (bool) $bloccato->delete();
        });

        if (! $eliminato) {
            return redirect()
                ->route('centri-estivi.show', $centro)
                ->with('error', 'Il centro estivo ha delle iscrizioni: disattivalo invece di eliminarlo.');
        }

        return redirect()
            ->route('centri-estivi.index')
            ->with('success', 'Centro estivo eliminato.');
    }

    /**
     * Ricerca dei soci da iscrivere: separata da soci.search, così basta il
     * permesso sui centri estivi. Esclude chi ha cessato di far parte
     * dell'associazione e mostra l'età, utile per riconoscere i minori.
     */
    public function cercaSoci(Request $request): JsonResponse
    {
        // centri_estivi.create è anche il permesso di iscrivere
        $this->authorize('create', CentroEstivo::class);

        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json([]);
        }

        $query = Socio::query()->whereNotIn('stato', Socio::STATI_CESSATI)->with('nucleo:id,nome');
        foreach (preg_split('/\s+/', $q) ?: [] as $token) {
            $query->where(function ($w) use ($token) {
                $w->where('nome', 'like', "%{$token}%")
                    ->orWhere('cognome', 'like', "%{$token}%");
            });
        }

        return response()->json(
            $query->orderBy('cognome')->orderBy('nome')->limit(20)->get(['id', 'nome', 'cognome', 'data_nascita', 'nucleo_id'])
                ->map(fn (Socio $s) => [
                    'id' => $s->id,
                    'nome_completo' => trim($s->cognome.' '.$s->nome),
                    'dettaglio' => collect([
                        $s->data_nascita !== null ? ((int) $s->data_nascita->diffInYears(now())).' anni' : null,
                        $s->nucleo?->nome !== null ? 'nucleo '.$s->nucleo->nome : null,
                    ])->filter()->join(' · '),
                ])
        );
    }
}
