<?php

namespace App\Http\Controllers\Rinnovi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Rinnovi\StampaMassivaTessereRequest;
use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Rinnovi\StampaMassivaTessereService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stampa massiva tessere (f.4): dalla lista tessere admin, con gli stessi
 * filtri (anno, ricerca, stato) o con selezione esplicita (ids[]),
 * produce un unico PDF multi-tessera per la stampa in blocco.
 */
class StampaMassivaTessereController extends Controller
{
    /**
     * Soglia della stampa sincrona: fino a qui le tessere si stampano nella
     * richiesta (PDF a blocchi, ZIP oltre un blocco). Oltre, la richiesta
     * viene rifiutata con un avviso invece di troncare in silenzio come
     * prima: la stampa in coda per numeri maggiori non c'è ancora (#58).
     */
    public const MAX_TESSERE = 500;

    public function __construct(private readonly StampaMassivaTessereService $stampa) {}

    public function pdf(StampaMassivaTessereRequest $request): Response|RedirectResponse
    {
        $associazione = $this->associazioneCorrente();

        if ($associazione === null) {
            return redirect()->route('dashboard')->with('warning', 'Seleziona prima un\'associazione.');
        }

        $query = $this->queryFiltrata($request);
        $totale = (clone $query)->count();

        if ($totale === 0) {
            return redirect()
                ->route('tessere.index', $request->only(['anno', 'search', 'stato']))
                ->with('warning', 'Nessuna tessera da stampare con i filtri selezionati.');
        }

        if ($totale > self::MAX_TESSERE) {
            return redirect()
                ->route('tessere.index', $request->only(['anno', 'search', 'stato']))
                ->with('warning', sprintf(
                    'Le tessere da stampare sono %d: se ne possono stampare al massimo %d alla volta. Restringi i filtri (per esempio con la ricerca) e stampa in più volte.',
                    $totale,
                    self::MAX_TESSERE,
                ));
        }

        $tessere = $query
            ->orderBy('soci.cognome')
            ->orderBy('soci.nome')
            ->orderBy('tessere.id')
            ->select('tessere.*');

        return $this->stampa->render($associazione, $tessere);
    }

    /**
     * Stessa semantica dei filtri della lista tessere (anno, ricerca, stato),
     * più la selezione esplicita ids[]. Tenant-scoped dal global scope.
     *
     * @return Builder<Tessera>
     */
    private function queryFiltrata(StampaMassivaTessereRequest $request): Builder
    {
        $query = Tessera::query()
            ->join('soci', 'tessere.socio_id', '=', 'soci.id')
            ->whereNull('soci.deleted_at');

        if ($ids = $request->validated('ids')) {
            return $query->whereIn('tessere.id', $ids);
        }

        $query->where('tessere.anno_validita', (int) ($request->validated('anno') ?? now()->year));

        $search = trim((string) ($request->validated('search') ?? ''));
        if ($search !== '') {
            foreach (preg_split('/\s+/', $search) ?: [] as $parola) {
                $like = '%'.addcslashes($parola, '%_\\').'%';
                $query->where(function (Builder $q) use ($like) {
                    $q->where('soci.nome', 'like', $like)
                        ->orWhere('soci.cognome', 'like', $like)
                        ->orWhere('soci.numero_socio', 'like', $like)
                        ->orWhere('tessere.numero_tessera', 'like', $like);
                });
            }
        }

        match ($request->validated('stato')) {
            Tessera::STATO_ATTIVA => $query->valide(),
            Tessera::STATO_SCADUTA => $query->scaduteEffettive(),
            Tessera::STATO_SOSPESA, Tessera::STATO_ANNULLATA => $query->where('tessere.stato', $request->validated('stato')),
            default => $query,
        };

        return $query;
    }

    private function associazioneCorrente(): ?Associazione
    {
        $id = session('associazione_id');

        return $id ? Associazione::query()->find($id) : null;
    }
}
