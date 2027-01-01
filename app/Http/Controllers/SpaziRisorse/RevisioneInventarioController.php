<?php

namespace App\Http\Controllers\SpaziRisorse;

use App\Http\Controllers\Controller;
use App\Http\Requests\CaricaLettureFileRequest;
use App\Http\Requests\SpaziRisorse\LetturaRevisioneRequest;
use App\Http\Requests\SpaziRisorse\RevisioneInventarioRequest;
use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\RevisioneInventario;
use App\Models\RevisioneInventarioLettura;
use App\Models\Sede;
use App\Models\Spazio;
use App\Models\Utente;
use App\Services\SpaziRisorse\RevisioneChiusaException;
use App\Services\SpaziRisorse\RevisioneInventario as RevisioneService;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Revisione inventariale delle attrezzature (issue #64): apertura con
 * perimetro, pagina di conta con fotocamera e lettore USB, letture in JSON,
 * importazione da file .txt/.csv, report PDF e CSV, chiusura.
 *
 * Dopo la chiusura letture e importazioni sono rifiutate; il report resta
 * quello congelato nelle righe.
 */
class RevisioneInventarioController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly RevisioneService $servizio) {}

    public function index(): View
    {
        $this->authorize('viewAny', RevisioneInventario::class);

        $revisioni = RevisioneInventario::query()
            ->with(['sede', 'filtroSpazio', 'apertaDa'])
            ->withCount('righe')
            ->orderByDesc('created_at')
            ->paginate(25);

        return view('spazi-risorse.revisioni.index', [
            'revisioni' => $revisioni,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', RevisioneInventario::class);

        // Utente limitato a delle sedi: solo le sue, senza "tutte le sedi"
        $perimetro = PerimetroSedi::sedi();

        return view('spazi-risorse.revisioni.create', [
            'sedi' => Sede::query()->when($perimetro !== null, fn ($q) => $q->whereKey($perimetro))->orderBy('nome')->get(),
            'sedeObbligatoria' => $perimetro !== null,
            'spazi' => Spazio::query()->orderBy('nome')->get(),
            'categorie' => Attrezzatura::categorieUsate(),
        ]);
    }

    public function store(RevisioneInventarioRequest $request): RedirectResponse
    {
        $this->authorize('create', RevisioneInventario::class);

        $revisione = $this->servizio->apri($request->validated(), $this->utente($request));

        return redirect()
            ->route('revisioni-inventario.show', $revisione)
            ->with('success', 'Revisione aperta: '.$revisione->righe()->count().' attrezzature da contare.');
    }

    public function show(RevisioneInventario $revisione): View
    {
        $this->authorize('view', $revisione);

        return view('spazi-risorse.revisioni.show', [
            'revisione' => $revisione->load(['sede', 'filtroSpazio', 'apertaDa', 'chiusaDa']),
            'righe' => $revisione->righe()->orderBy('nome')->get(),
            'riepilogo' => $this->servizio->riepilogo($revisione),
            'letturePerEsito' => $this->letturePerEsito($revisione),
            'ultimeLetture' => $revisione->letture()->with(['riga', 'spazioRilevato'])->latest()->limit(15)->get(),
            'spazi' => Spazio::query()->orderBy('nome')->get(['id', 'nome']),
            'puoAggiornare' => $revisione->isAperta() && request()->user()?->can('update', $revisione),
            'puoSegnarePerse' => (bool) request()->user()?->can('segnaPerse', $revisione),
        ]);
    }

    /**
     * Lettura dal vivo (fotocamera o lettore USB), risposta JSON.
     */
    public function lettura(LetturaRevisioneRequest $request, RevisioneInventario $revisione): JsonResponse
    {
        $this->authorize('update', $revisione);

        $dati = $request->validated();

        try {
            $lettura = $this->servizio->registraLettura(
                $revisione,
                $dati['codice'],
                $dati['sorgente'],
                $dati['spazio_rilevato_id'] ?? null,
                $this->utente($request),
            );
        } catch (RevisioneChiusaException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage(), 'code' => 'revisione_chiusa'], 409);
        }

        $riga = $lettura->riga;

        return response()->json([
            'success' => true,
            'esito' => $lettura->esito,
            'messaggio' => self::messaggio($lettura->esito),
            'codice' => $lettura->codice,
            'riga' => $riga === null ? null : [
                'id' => $riga->id,
                'nome' => $riga->nome,
                'attese' => $riga->attese,
                'trovate' => $riga->trovate,
                'fuori_posto' => $riga->fuori_posto,
                'in_prestito' => $riga->in_prestito,
                'mancanti' => $riga->mancanti(),
            ],
            'riepilogo' => $this->servizio->riepilogo($revisione),
        ]);
    }

    /**
     * Importazione delle letture da un file .txt/.csv del lettore.
     */
    public function importa(CaricaLettureFileRequest $request, RevisioneInventario $revisione): RedirectResponse
    {
        $this->authorize('update', $revisione);

        $request->validate([
            'spazio_rilevato_id' => [
                'nullable',
                'uuid',
                Rule::exists((new Spazio)->getTable(), 'id')->where('associazione_id', $revisione->associazione_id),
            ],
        ]);

        if (! $revisione->isAperta()) {
            return back()->with('error', 'La revisione è chiusa: non accetta più letture.');
        }

        $conteggi = array_fill_keys(RevisioneInventarioLettura::ESITI, 0);
        $spazio = $request->filled('spazio_rilevato_id') ? (string) $request->input('spazio_rilevato_id') : null;

        try {
            foreach ($request->codici() as $codice) {
                $lettura = $this->servizio->registraLettura(
                    $revisione,
                    $codice,
                    RevisioneInventarioLettura::SORGENTE_FILE,
                    $spazio,
                    $this->utente($request),
                );
                $conteggi[$lettura->esito]++;
            }
        } catch (RevisioneChiusaException $e) {
            return back()->with('error', $e->getMessage());
        }

        $parti = [];
        foreach ($conteggi as $esito => $numero) {
            if ($numero > 0) {
                $parti[] = self::etichetta($esito).': '.$numero;
            }
        }

        return redirect()
            ->route('revisioni-inventario.show', $revisione)
            ->with('success', 'File importato ('.array_sum($conteggi).' letture). '.implode(', ', $parti).'.')
            ->with('importazione', $conteggi);
    }

    public function chiudi(Request $request, RevisioneInventario $revisione): RedirectResponse
    {
        $this->authorize('update', $revisione);

        $segnaPerse = $request->boolean('segna_perse');
        if ($segnaPerse) {
            $this->authorize('segnaPerse', $revisione);
        }

        try {
            $this->servizio->chiudi($revisione, $this->utente($request), $segnaPerse);
        } catch (RevisioneChiusaException) {
            return back()->with('error', 'La revisione è già chiusa.');
        }

        return redirect()
            ->route('revisioni-inventario.show', $revisione)
            ->with('success', $segnaPerse
                ? 'Revisione chiusa: i pezzi mancanti sono stati tolti dall\'inventario.'
                : 'Revisione chiusa.');
    }

    public function reportPdf(RevisioneInventario $revisione): Response
    {
        $this->authorize('view', $revisione);

        $pdf = Pdf::loadView('spazi-risorse.revisioni.report-pdf', [
            'revisione' => $revisione->load(['sede', 'filtroSpazio', 'apertaDa', 'chiusaDa']),
            'righe' => $revisione->righe()->orderBy('nome')->get(),
            'riepilogo' => $this->servizio->riepilogo($revisione),
            'letturePerEsito' => $this->letturePerEsito($revisione),
            'associazione' => Associazione::query()->find($revisione->associazione_id),
        ])->setPaper('a4', 'portrait');

        return $pdf->download($this->nomeFile($revisione).'.pdf');
    }

    public function reportCsv(RevisioneInventario $revisione): StreamedResponse
    {
        $this->authorize('view', $revisione);

        $righe = $revisione->righe()->orderBy('nome')->get();

        return response()->streamDownload(function () use ($righe): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga(['Codice', 'Nome', 'Categoria', 'Spazio', 'Ubicazione', 'Attese', 'Trovate', 'Fuori posto', 'In prestito', 'Mancanti']), ';');
            foreach ($righe as $riga) {
                fputcsv($out, CellaSicura::riga([
                    $riga->codice_inventario,
                    $riga->nome,
                    $riga->categoria,
                    $riga->spazio_nome,
                    $riga->ubicazione,
                    $riga->attese,
                    $riga->trovate,
                    $riga->fuori_posto,
                    $riga->in_prestito,
                    $riga->mancanti(),
                ]), ';');
            }
            fclose($out);
        }, $this->nomeFile($revisione).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @api usato dalle viste della revisione
     */
    public static function etichetta(string $esito): string
    {
        return match ($esito) {
            RevisioneInventarioLettura::ESITO_TROVATA => 'Trovate',
            RevisioneInventarioLettura::ESITO_FUORI_POSTO => 'Fuori posto',
            RevisioneInventarioLettura::ESITO_IN_PRESTITO => 'In prestito',
            RevisioneInventarioLettura::ESITO_SCONOSCIUTA => 'Sconosciute',
            RevisioneInventarioLettura::ESITO_RIPETUTA => 'Ripetute',
            default => $esito,
        };
    }

    private static function messaggio(string $esito): string
    {
        return match ($esito) {
            RevisioneInventarioLettura::ESITO_TROVATA => 'Pezzo contato.',
            RevisioneInventarioLettura::ESITO_FUORI_POSTO => 'Pezzo contato, ma in uno spazio diverso da quello registrato.',
            RevisioneInventarioLettura::ESITO_IN_PRESTITO => 'Tutti i pezzi presenti sono già contati: questo risulta in prestito.',
            RevisioneInventarioLettura::ESITO_SCONOSCIUTA => 'Codice non presente in questa revisione.',
            RevisioneInventarioLettura::ESITO_RIPETUTA => 'Lettura ripetuta: tutti i pezzi di questa attrezzatura sono già contati.',
            default => '',
        };
    }

    /**
     * @return array<string, int>
     */
    private function letturePerEsito(RevisioneInventario $revisione): array
    {
        $conteggi = array_fill_keys(RevisioneInventarioLettura::ESITI, 0);

        $revisione->letture()
            ->selectRaw('esito, count(*) as totale')
            ->groupBy('esito')
            ->pluck('totale', 'esito')
            ->each(function ($totale, $esito) use (&$conteggi): void {
                $conteggi[(string) $esito] = (int) $totale;
            });

        return $conteggi;
    }

    private function nomeFile(RevisioneInventario $revisione): string
    {
        return 'revisione-inventario-'.OraItaliana::di($revisione->created_at)?->format('Ymd').'-'.substr($revisione->id, 0, 8);
    }

    private function utente(Request $request): ?Utente
    {
        $utente = $request->user();

        return $utente instanceof Utente ? $utente : null;
    }
}
