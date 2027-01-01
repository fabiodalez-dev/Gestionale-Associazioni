<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\AssegnazioneIstruttoreRequest;
use App\Http\Requests\Asd\IstruttoreRequest;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Istruttore;
use App\Models\PropostaOre;
use App\Models\Socio;
use App\Services\Asd\CompensiService;
use App\Services\Asd\OreIstruttoriService;
use App\Services\Asd\SchedeMinori;
use App\Services\VolontariTurni\Abilitazioni;
use App\Support\OraItaliana;
use App\Support\ParolaDocente;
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

    /** Righe di ore per pagina nella scheda. */
    public const ORE_PER_PAGINA = 50;

    /** Soci proposti per il collegamento (più quello già collegato). */
    public const MASSIMO_SOCI = 2000;

    public function __construct(
        private readonly OreIstruttoriService $ore,
        private readonly CompensiService $compensi,
        private readonly Abilitazioni $abilitazioni,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Istruttore::class);

        $stato = (string) $request->query('stato', 'attivi');
        $cerca = trim((string) $request->query('cerca', ''));

        $istruttori = Istruttore::query()
            ->withCount(['assegnazioni', 'proposteOre as proposte_in_attesa' => fn (Builder $q) => $q->where('stato', PropostaOre::STATO_IN_ATTESA)])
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

        return redirect()->route('istruttori.show', $istruttore)->with('success', ParolaDocente::in('Istruttore aggiunto. Ora puoi assegnargli i corsi.'));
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

        // Paginate: ogni riga, anche la più vecchia, resta raggiungibile
        // (le ore non liquidate si possono ancora eliminare)
        $ore = $istruttore->ore()
            ->with(['corso' => fn ($q) => $q->withTrashed()->select('id', 'nome'), 'compenso:id,periodo_dal,periodo_al'])
            ->orderByDesc('data')
            ->orderByDesc('created_at')
            ->paginate(self::ORE_PER_PAGINA, ['*'], 'pagina_ore')
            ->withQueryString();

        [$dal, $al] = $this->periodo($request);
        $anteprima = $request->filled(['dal', 'al']) && $al->gte($dal)
            ? $this->compensi->calcola($istruttore, $dal, $al)
            : null;

        return view('asd.istruttori.show', [
            'istruttore' => $istruttore->load('socio:id,nome,cognome,numero_socio'),
            'assegnazioni' => $assegnazioni,
            'mancano' => $this->abilitazioni->perIstruttore($istruttore, $assegnazioni->pluck('corso')->filter()),
            'corsiDisponibili' => Corso::query()
                ->whereNotIn('id', $assegnazioni->pluck('corso_id'))
                ->where('stato', '!=', Corso::STATO_ARCHIVIATO)
                ->orderBy('nome')
                ->get(['id', 'nome']),
            'proposte' => $istruttore->proposteOre()->with(['corso' => fn ($q) => $q->withTrashed()->select('id', 'nome')])->where('stato', PropostaOre::STATO_IN_ATTESA)->orderBy('data')->get(),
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
            'soci' => $this->soci($istruttore->socio_id),
        ]);
    }

    public function update(IstruttoreRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('update', $istruttore);

        $istruttore->update($request->dati());

        return redirect()->route('istruttori.show', $istruttore)->with('success', ParolaDocente::in('Istruttore aggiornato.'));
    }

    /**
     * Eliminazione (cestino): ore e compensi restano, le lezioni
     * mantengono il riferimento. Rifiutata finché ci sono ore da liquidare
     * o compensi da pagare: dopo l'eliminazione la scheda (e quindi la
     * liquidazione) non è più raggiungibile.
     */
    public function destroy(Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('delete', $istruttore);

        $daLiquidare = $istruttore->ore()->whereNull('compenso_id')->exists();
        $daPagare = $istruttore->compensi()->whereNull('data_pagamento')->exists();
        if ($daLiquidare || $daPagare) {
            return redirect()->route('istruttori.show', $istruttore)->with('error', match (true) {
                $daLiquidare && $daPagare => "{$istruttore->nome_completo} ha ore da liquidare e compensi da pagare: sistemali prima di eliminarlo, oppure segnalo come non attivo.",
                $daLiquidare => "{$istruttore->nome_completo} ha ore da liquidare: liquidale o eliminale prima di eliminarlo, oppure segnalo come non attivo.",
                default => "{$istruttore->nome_completo} ha compensi da pagare: pagali o eliminali prima di eliminarlo, oppure segnalo come non attivo.",
            });
        }

        $istruttore->delete();

        return redirect()->route('istruttori.index')->with('success', ParolaDocente::in("Istruttore «{$istruttore->nome_completo}» eliminato."));
    }

    /** Chi può leggere le schede dei minori decide quali istruttori le aprono dall'area soci. */
    public function schedeMinori(Request $request, Istruttore $istruttore, SchedeMinori $schede): RedirectResponse
    {
        $this->authorize('autorizzaSchedeMinori', $istruttore);
        abort_unless($schede->attive($istruttore->associazione), 404);
        $istruttore->forceFill(['vede_schede_minori' => $istruttore->socio_id !== null && $request->boolean('vede_schede_minori')])->save();

        return redirect()->route('istruttori.show', $istruttore)->with('success', $istruttore->vede_schede_minori ? 'Autorizzazione data.' : 'Autorizzazione tolta.');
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
            throw ValidationException::withMessages(['corso_id' => ParolaDocente::in('Il corso è già assegnato all\'istruttore.')]);
        }

        $corso = Corso::query()->whereKey($request->validated('corso_id'))->firstOrFail();

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Corso assegnato.')
            ->with('warning', $this->abilitazioni->frase($istruttore->nome_completo, $this->abilitazioni->perIstruttore($istruttore, collect([$corso]))[$corso->id] ?? []));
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

        return redirect()->route('istruttori.show', $istruttore)->with('success', ParolaDocente::in('Corso tolto all\'istruttore. Le ore già registrate restano.'));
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
            $leggi('dal', OraItaliana::giorno()->subMonthNoOverflow()->startOfMonth()),
            $leggi('al', OraItaliana::giorno()->subMonthNoOverflow()->endOfMonth()->startOfDay()),
        ];
    }

    /**
     * Soci attivi per il collegamento facoltativo. Il socio già collegato
     * c'è sempre, anche oltre il limite: altrimenti il form mostrerebbe
     * «Nessuno» e un salvataggio qualsiasi scollegherebbe il socio.
     *
     * @return Collection<int, Socio>
     */
    private function soci(?string $collegato = null): Collection
    {
        $soci = Socio::query()
            ->whereNull('deleted_at')
            ->orderBy('cognome')
            ->orderBy('nome')
            ->limit(self::MASSIMO_SOCI)
            ->get(['id', 'nome', 'cognome', 'numero_socio']);

        if ($collegato !== null && ! $soci->contains('id', $collegato)) {
            $socio = Socio::query()->whereNull('deleted_at')->find($collegato, ['id', 'nome', 'cognome', 'numero_socio']);
            if ($socio !== null) {
                $soci->prepend($socio);
            }
        }

        return $soci;
    }
}
