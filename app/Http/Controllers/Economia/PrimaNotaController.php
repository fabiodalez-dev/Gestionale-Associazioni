<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Http\Requests\Economia\SalvaMovimentoRequest;
use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Conto;
use App\Models\Esercizio;
use App\Models\Movimento;
use App\Models\Progetto;
use App\Models\PropostaMovimento;
use App\Models\RimborsoSpese;
use App\Models\Utente;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Economia\AccreditiOnline;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\GiustificativiAnno;
use App\Services\Economia\MovimentiRicorrenti;
use App\Services\Economia\PrimaNotaService;
use App\Services\RegistroAttivita\Annota;
use App\Support\Media\CaricaAllegato;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Prima nota (f.13 del piano "Gestione 2"): CRUD dei movimenti manuali
 * con saldo progressivo e categorie seedate per tenant al primo accesso.
 * I movimenti generati automaticamente dai pagamenti (origine presente)
 * sono in sola lettura: non si modificano né si eliminano per mantenere
 * la coerenza con gli incassi reali.
 */
class PrimaNotaController extends Controller
{
    use AuthorizesRequests;

    /** Date ricorrenti mostrate insieme: registrate le prime, compaiono le altre. */
    private const PROPOSTE = 30;

    public function __construct(protected PrimaNotaService $primaNota) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Movimento::class);

        // Categorie seedate per tenant al primo accesso (f.13)
        $tenantId = (string) (session('associazione_id') ?? $request->user()?->associazione_id);

        if ($tenantId !== '') {
            $this->primaNota->seedCategorie($tenantId);
        }

        $query = $this->applicaFiltri(Movimento::query(), $request)
            ->with(['categoria', 'origine', 'progetto', 'conto'])
            ->withCount('media')
            ->orderByDesc('data')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $movimenti = $query->paginate(25)->withQueryString();

        // Dei rimborsi si contano i file caricati: la nota spese la fa il gestionale e fra gli allegati non c'è (#287)
        $movimenti->getCollection()->loadMorphCount('origine', [
            RimborsoSpese::class => ['media' => fn (Builder $media) => $media->where('collection_name', '!=', RimborsoSpese::COLLEZIONE_DISTINTA)],
        ] + array_fill_keys(Movimento::ORIGINI_CON_ALLEGATI, ['media']));

        // Saldo progressivo (sul set filtrato): il saldo della prima riga
        // della pagina è il totale meno le righe più recenti (pagine precedenti)
        $saldoTotale = $this->sommaConSegno($this->applicaFiltri(Movimento::query(), $request));

        $offset = ($movimenti->currentPage() - 1) * $movimenti->perPage();

        $sommaPrecedenti = $offset > 0
            ? $this->applicaFiltri(Movimento::query(), $request)
                ->orderByDesc('data')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($offset)
                ->get(['tipo', 'importo'])
                ->sum(fn (Movimento $m) => $m->importoConSegno())
            : 0.0;

        $saldoCorrente = $saldoTotale - $sommaPrecedenti;
        $saldi = [];

        foreach ($movimenti as $movimento) {
            $saldi[$movimento->id] = $saldoCorrente;
            $saldoCorrente -= $movimento->importoConSegno();
        }

        return view('economia.prima-nota.index', [
            'movimenti' => $movimenti,
            'saldi' => $saldi,
            'proposte' => PropostaMovimento::query()->daRegistrare()->with('ricorrente.categoria')->orderBy('data')->orderBy('id')->limit(self::PROPOSTE)->get(),
            'calendario' => CalendarioEsercizi::delTenant(),
            'eserciziChiusi' => Esercizio::query()->chiusi()->get(['id', 'dal', 'al']),
            'saldoTotale' => $saldoTotale,
            'totaleEntrate' => (float) $this->applicaFiltri(Movimento::query(), $request)->entrate()->sum('importo'),
            'totaleUscite' => (float) $this->applicaFiltri(Movimento::query(), $request)->uscite()->sum('importo'),
            'categorie' => CategoriaMovimento::query()->orderBy('tipo')->orderBy('nome')->get(),
            // f.13 piano "Organizzazione 3": progetti del tenant per select e filtro
            'progetti' => Progetto::query()->orderBy('nome')->get(['id', 'nome']),
            'conti' => Conto::query()->orderBy('nome')->get(['id', 'nome', 'attivo']),
            'asdAttiva' => $this->asdAttiva($tenantId),
            'filtri' => [
                'dal' => $request->query('dal'),
                'al' => $request->query('al'),
                'tipo' => $request->query('tipo'),
                'categoria_id' => $request->query('categoria_id'),
                'progetto_id' => $request->query('progetto_id'),
                'giustificativi' => $request->query('giustificativi'),
                'conto_id' => $request->query('conto_id'),
            ],
        ]);
    }

    public function store(SalvaMovimentoRequest $request): RedirectResponse
    {
        $this->authorize('create', Movimento::class);

        $this->conAllegati($request, fn () => Movimento::create([
            'tipo' => $request->validated('tipo'),
            'importo' => $request->validated('importo'),
            'data' => $request->validated('data'),
            'categoria_id' => $request->validated('categoria_id'),
            'descrizione' => $request->validated('descrizione'),
            'metodo' => $request->validated('metodo'),
            'conto_id' => $request->validated('conto_id'),
            'progetto_id' => $request->validated('progetto_id'),
            'sede_id' => $request->validated('sede_id'),
            // Natura fiscale (modalità ASD/SSD): vuota = quella della categoria
            'natura' => $request->validated('natura'),
            'registrato_da' => $request->user()?->id,
        ]));

        return $this->avvisaContanti($request->validated('metodo'), (float) $request->validated('importo'), redirect()->route('prima-nota.index')
            ->with('success', 'Movimento registrato.'));
    }

    /** Registra una data di un movimento ricorrente, con l'importo e il giorno veri. */
    public function registraProposta(Request $request, PropostaMovimento $proposta, MovimentiRicorrenti $ricorrenti): RedirectResponse
    {
        $ricorrente = $proposta->ricorrente()->firstOrFail();
        $this->authorize('registra', $ricorrente);
        $dati = $request->validateWithBag('proposta', [
            'data' => ['required', 'date_format:Y-m-d'],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
        ]);
        try {
            $movimento = $ricorrenti->registra($proposta, $dati['data'], (string) $dati['importo'], $request->user()?->id);
        } catch (ValidationException $e) {
            throw $e->errorBag('proposta');
        }

        return $this->avvisaContanti($movimento->metodo, (float) $movimento->importo, back()->with('success', 'Movimento registrato: '.$movimento->descrizione.'.'));
    }

    /** La data non si registra: quel mese non c'è stato niente da pagare o da incassare. */
    public function saltaProposta(PropostaMovimento $proposta, MovimentiRicorrenti $ricorrenti): RedirectResponse
    {
        $this->authorize('registra', $proposta->ricorrente()->firstOrFail());
        try {
            $ricorrenti->salta($proposta);
        } catch (ValidationException $e) {
            throw $e->errorBag('proposta');
        }

        return back()->with('success', 'Data saltata.');
    }

    public function update(SalvaMovimentoRequest $request, Movimento $movimento): RedirectResponse
    {
        $this->authorize('update', $movimento);

        if ($movimento->origine_id !== null) {
            return redirect()->route('prima-nota.index')
                ->with('error', 'I movimenti generati automaticamente dai pagamenti non sono modificabili.');
        }

        $this->conAllegati($request, function () use ($request, $movimento): Movimento {
            $dati = $request->safe()->except('file');
            if ($movimento->conto_id !== null && $movimento->conto === null) {
                // Conto di un'altra sede, che chi modifica non vede: resta quello
                unset($dati['conto_id']);
            } else {
                // Il conto scelto dal metodo cambia con il metodo o la sede; uno scelto a mano resta
                $sede = array_key_exists('sede_id', $dati) ? $dati['sede_id'] : $movimento->sede_id;
                $cambiato = ($dati['metodo'] ?? null) !== $movimento->metodo || $sede !== $movimento->sede_id;
                if ($cambiato && ($dati['conto_id'] ?? null) === $movimento->conto_id && $movimento->conto_id === Conto::perMetodo($movimento->associazione_id, $movimento->metodo, $movimento->sede_id)) {
                    $dati['conto_id'] = null;
                }
                $dati['conto_id'] ??= Conto::perMetodo($movimento->associazione_id, $dati['metodo'] ?? null, $sede);
            }
            $movimento->update($dati);

            return $movimento;
        });

        return $this->avvisaContanti($request->validated('metodo'), (float) $request->validated('importo'), redirect()->route('prima-nota.index')
            ->with('success', 'Movimento aggiornato.'));
    }

    /** Sposta il movimento su un altro conto: vale anche per quelli automatici, che per il resto non si toccano. */
    public function conto(Request $request, Movimento $movimento, AccreditiOnline $accrediti): RedirectResponse
    {
        $this->authorize('update', $movimento);
        $conto = Conto::query()->findOrFail($request->validate(['conto_id' => ['required', 'uuid']])['conto_id']);
        if ($movimento->conto_id !== null && $movimento->conto === null) {
            return back()->with('error', 'Il movimento è sul conto di un\'altra sede.');
        }
        DB::transaction(function () use ($movimento, $conto, $accrediti): void {
            $movimento->update(['conto_id' => $conto->id]);
            $accrediti->sposta($movimento);
        });

        return back()->with('success', "Movimento spostato su {$conto->nome}.");
    }

    /** Avvisa, senza bloccare, se il movimento in contanti supera il limite di legge. */
    private function avvisaContanti(?string $metodo, float $importo, RedirectResponse $risposta): RedirectResponse
    {
        $associazione = Associazione::query()->find(session('associazione_id'));
        if ($associazione === null || ! ControlloSoglie::inContanti($metodo)) {
            return $risposta;
        }
        $limite = ControlloSoglie::limiteContanti($associazione);

        return $importo < $limite ? $risposta
            : $risposta->with('warning', 'Da '.number_format($limite, 0, ',', '.').' € in su la legge non ammette i contanti: controlla il metodo di pagamento.');
    }

    public function destroy(Movimento $movimento): RedirectResponse
    {
        $this->authorize('delete', $movimento);

        if ($movimento->origine_id !== null) {
            return redirect()->route('prima-nota.index')
                ->with('error', 'I movimenti generati automaticamente dai pagamenti non sono eliminabili.');
        }

        $movimento->delete();

        return redirect()->route('prima-nota.index')
            ->with('success', 'Movimento eliminato.');
    }

    /**
     * ZIP dei giustificativi dell'anno, con l'elenco dei movimenti.
     */
    public function giustificativi(Request $request, GiustificativiAnno $giustificativi): BinaryFileResponse|RedirectResponse
    {
        $this->authorize('viewAny', Movimento::class);
        $anno = (int) $request->validate(['anno' => ['required', 'integer', 'between:2000,2100']])['anno'];

        $calendario = CalendarioEsercizi::delTenant();
        /** @var Utente $utente */
        $utente = $request->user();
        [$dal, $al] = $calendario->giorni($anno);
        $zip = $giustificativi->zip($dal, $al, $utente);
        if ($zip === null) {
            return redirect()->route('prima-nota.index')->with('error', "Nessun giustificativo per il {$calendario->etichetta($anno)}.");
        }

        Annota::esportazione(Movimento::class, "Giustificativi {$calendario->etichetta($anno)}");

        return response()->download($zip, 'giustificativi-'.str_replace('/', '-', $calendario->etichetta($anno)).'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * Salva il movimento e i file caricati insieme: o tutti e due o nessuno.
     *
     * @param  callable(): Movimento  $salva
     */
    private function conAllegati(SalvaMovimentoRequest $request, callable $salva): void
    {
        DB::transaction(function () use ($request, $salva): void {
            $movimento = $salva();
            foreach ($request->file('file') ?? [] as $file) {
                CaricaAllegato::su($movimento, $file, $request->user()?->id);
            }
        });
    }

    /**
     * Natura fiscale nei form e nell'elenco solo con la modalità ASD/SSD attiva.
     */
    protected function asdAttiva(string $tenantId): bool
    {
        return $tenantId !== '' && (Associazione::query()->find($tenantId)?->asd()->attiva ?? false);
    }

    /**
     * Filtri comuni: periodo, tipo, categoria.
     *
     * @param  Builder<Movimento>  $query
     * @return Builder<Movimento>
     */
    protected function applicaFiltri(Builder $query, Request $request): Builder
    {
        if (filled($request->query('dal'))) {
            $query->whereDate('data', '>=', (string) $request->query('dal'));
        }

        if (filled($request->query('al'))) {
            $query->whereDate('data', '<=', (string) $request->query('al'));
        }

        if (in_array($request->query('tipo'), Movimento::TIPI, true)) {
            $query->where('tipo', $request->query('tipo'));
        }

        if (filled($request->query('categoria_id'))) {
            $query->where('categoria_id', (string) $request->query('categoria_id'));
        }

        // f.13 piano "Organizzazione 3": filtro per progetto imputato
        if (filled($request->query('progetto_id'))) {
            $query->where('progetto_id', (string) $request->query('progetto_id'));
        }

        if (filled($request->query('conto_id'))) {
            $request->query('conto_id') === 'nessuno' ? $query->whereNull('conto_id') : $query->where('conto_id', (string) $request->query('conto_id'));
        }

        if ($request->query('giustificativi') === 'senza') {
            $query->senzaGiustificativo();
        }

        return $query;
    }

    /**
     * Somma con segno (entrate − uscite) del set filtrato.
     *
     * @param  Builder<Movimento>  $query
     */
    protected function sommaConSegno(Builder $query): float
    {
        $entrate = (float) (clone $query)->entrate()->sum('importo');
        $uscite = (float) (clone $query)->uscite()->sum('importo');

        return $entrate - $uscite;
    }
}
