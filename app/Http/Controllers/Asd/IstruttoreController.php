<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\AssegnazioneIstruttoreRequest;
use App\Http\Requests\Asd\IstruttoreRequest;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Istruttore;
use App\Models\Socio;
use App\Services\Asd\CompensiService;
use App\Services\Asd\OreIstruttoriService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Istruttori e allenatori (modalità ASD/SSD, issue #83, fase 4): elenco,
 * scheda con corsi assegnati, ore e compensi, anagrafica. Permessi del
 * modulo istruttori (IstruttorePolicy): dati economici, non visibili a
 * operatore e responsabile di sede.
 */
class IstruttoreController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly OreIstruttoriService $ore,
        private readonly CompensiService $compensi,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Istruttore::class);

        $stato = (string) $request->query('stato', 'attivi');
        $cerca = trim((string) $request->query('cerca', ''));

        $istruttori = Istruttore::query()
            ->withCount('assegnazioni')
            ->withSum(['ore as ore_da_liquidare' => fn (Builder $q) => $q->whereNull('compenso_id')], 'ore')
            ->when($stato === 'attivi', fn (Builder $q) => $q->where('attivo', true))
            ->when($stato === 'non_attivi', fn (Builder $q) => $q->where('attivo', false))
            ->when($cerca !== '', function (Builder $q) use ($cerca): void {
                $like = '%'.addcslashes($cerca, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('cognome', 'like', $like)
                    ->orWhere('nome', 'like', $like)
                    ->orWhere('qualifica', 'like', $like));
            })
            ->orderBy('cognome')
            ->orderBy('nome')
            ->paginate(50)
            ->withQueryString();

        return view('asd.istruttori.index', [
            'istruttori' => $istruttori,
            'stato' => $stato,
            'cerca' => $cerca,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Istruttore::class);

        return view('asd.istruttori.form', [
            'istruttore' => new Istruttore,
            'soci' => $this->soci(),
        ]);
    }

    public function store(IstruttoreRequest $request): RedirectResponse
    {
        $this->authorize('create', Istruttore::class);

        $istruttore = Istruttore::query()->create($request->dati() + [
            'associazione_id' => Istruttore::currentAssociazioneId(),
        ]);

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Istruttore aggiunto. Ora puoi assegnargli i corsi.');
    }

    /**
     * Scheda: corsi, lezioni svolte da registrare, ore, compensi e, con
     * dal/al nella query, il calcolo del compenso del periodo.
     */
    public function show(Request $request, Istruttore $istruttore): View
    {
        $this->authorize('view', $istruttore);

        $assegnazioni = $istruttore->assegnazioni()
            ->with(['corso' => fn ($q) => $q->withTrashed()->select('id', 'nome', 'stato', 'deleted_at')])
            ->get()
            ->sortBy(fn (CorsoIstruttore $a) => mb_strtolower($a->corso->nome ?? ''))
            ->values();

        $ore = $istruttore->ore()
            ->with(['corso' => fn ($q) => $q->withTrashed()->select('id', 'nome'), 'compenso:id,periodo_dal,periodo_al'])
            ->orderByDesc('data')
            ->limit(100)
            ->get();

        [$dal, $al] = $this->periodo($request);
        $anteprima = $request->filled(['dal', 'al']) && $al->gte($dal)
            ? $this->compensi->calcola($istruttore, $dal, $al)
            : null;

        return view('asd.istruttori.show', [
            'istruttore' => $istruttore->load('socio:id,nome,cognome,numero_socio'),
            'assegnazioni' => $assegnazioni,
            'corsiDisponibili' => Corso::query()
                ->whereNotIn('id', $assegnazioni->pluck('corso_id'))
                ->where('stato', '!=', Corso::STATO_ARCHIVIATO)
                ->orderBy('nome')
                ->get(['id', 'nome']),
            'lezioniDaRegistrare' => $this->ore->lezioniDaRegistrare($istruttore),
            'ore' => $ore,
            'oreDaLiquidare' => (float) $istruttore->ore()->whereNull('compenso_id')->sum('ore'),
            'compensi' => $istruttore->compensi()->orderByDesc('periodo_al')->get(),
            'dal' => $dal,
            'al' => $al,
            'anteprima' => $anteprima,
        ]);
    }

    public function edit(Istruttore $istruttore): View
    {
        $this->authorize('update', $istruttore);

        return view('asd.istruttori.form', [
            'istruttore' => $istruttore,
            'soci' => $this->soci(),
        ]);
    }

    public function update(IstruttoreRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('update', $istruttore);

        $istruttore->update($request->dati());

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Istruttore aggiornato.');
    }

    /**
     * Eliminazione (cestino): ore e compensi restano, le lezioni
     * mantengono il riferimento.
     */
    public function destroy(Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('delete', $istruttore);

        $istruttore->delete();

        return redirect()->route('istruttori.index')->with('success', "Istruttore «{$istruttore->nome_completo}» eliminato.");
    }

    public function assegna(AssegnazioneIstruttoreRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('update', $istruttore);

        try {
            CorsoIstruttore::query()->create([
                'associazione_id' => $istruttore->associazione_id,
                'istruttore_id' => $istruttore->id,
                'corso_id' => $request->validated('corso_id'),
                'tariffa_oraria' => $request->validated('tariffa_oraria'),
                'percentuale' => $request->validated('percentuale'),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['corso_id' => 'Il corso è già assegnato all\'istruttore.']);
        }

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Corso assegnato.');
    }

    public function aggiornaAssegnazione(AssegnazioneIstruttoreRequest $request, Istruttore $istruttore, CorsoIstruttore $assegnazione): RedirectResponse
    {
        $this->authorize('update', $istruttore);
        abort_unless($assegnazione->istruttore_id === $istruttore->id, 404);

        $assegnazione->update([
            'tariffa_oraria' => $request->validated('tariffa_oraria'),
            'percentuale' => $request->validated('percentuale'),
        ]);

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Tariffe del corso aggiornate. Valgono per le ore registrate da ora in poi.');
    }

    public function rimuoviAssegnazione(Istruttore $istruttore, CorsoIstruttore $assegnazione): RedirectResponse
    {
        $this->authorize('update', $istruttore);
        abort_unless($assegnazione->istruttore_id === $istruttore->id, 404);

        $assegnazione->delete();

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Corso tolto all\'istruttore. Le ore già registrate restano.');
    }

    /**
     * Periodo del calcolo: dalla query o, di default, il mese scorso.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodo(Request $request): array
    {
        $leggi = function (string $chiave, Carbon $default) use ($request): Carbon {
            $valore = $request->query($chiave);
            if (! is_string($valore) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valore) !== 1) {
                return $default;
            }
            try {
                return Carbon::createFromFormat('!Y-m-d', $valore) ?: $default;
            } catch (\Throwable) {
                return $default;
            }
        };

        return [
            $leggi('dal', now()->subMonthNoOverflow()->startOfMonth()),
            $leggi('al', now()->subMonthNoOverflow()->endOfMonth()->startOfDay()),
        ];
    }

    /**
     * Soci attivi per il collegamento facoltativo.
     *
     * @return Collection<int, Socio>
     */
    private function soci(): Collection
    {
        return Socio::query()
            ->whereNull('deleted_at')
            ->orderBy('cognome')
            ->orderBy('nome')
            ->limit(2000)
            ->get(['id', 'nome', 'cognome', 'numero_socio']);
    }
}
