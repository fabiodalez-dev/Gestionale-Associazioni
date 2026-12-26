<?php

namespace App\Http\Controllers\Rinnovi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Rinnovi\StampaMassivaTessereRequest;
use App\Models\Associazione;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Pdf\PdfABlocchi;
use App\Services\RegistroAttivita\Annota;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Services\Rinnovi\StampaMassivaTessereService;
use App\Services\Sistema\CronDiRiserva;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stampa massiva tessere (f.4): dalla lista tessere admin, con gli stessi
 * filtri (anno, ricerca, stato) o con selezione esplicita (ids[]),
 * produce i PDF multi-tessera per la stampa in blocco.
 *
 * A blocchi (#58): fino a MAX_TESSERE nella richiesta (un PDF, o uno ZIP
 * di parti oltre un blocco); oltre, fino a MAX_TESSERE_IN_CODA, la stampa
 * va in coda e chi l'ha chiesta riceve una notifica con il link allo ZIP
 * (StampaMassivaInCoda). Oltre ancora la richiesta viene rifiutata.
 *
 * Il formato di stampa (issue #47) vale in entrambi i casi: nella
 * richiesta e, salvato nel lotto, nei job della coda.
 */
class StampaMassivaTessereController extends Controller
{
    /**
     * Soglia della stampa sincrona: fino a qui le tessere si stampano nella
     * richiesta (PDF a blocchi, ZIP oltre un blocco). Oltre si va in coda.
     */
    public const MAX_TESSERE = 500;

    /** Tetto della stampa in coda: oltre, restringere i filtri. */
    public const MAX_TESSERE_IN_CODA = 10000;

    public function __construct(
        private readonly StampaMassivaTessereService $stampa,
        private readonly StampaMassivaInCoda $coda,
        private readonly CronDiRiserva $cronDiRiserva,
    ) {}

    public function pdf(StampaMassivaTessereRequest $request): Response|RedirectResponse
    {
        $associazione = $this->associazioneCorrente();

        if ($associazione === null) {
            return redirect()->route('dashboard')->with('warning', 'Seleziona prima un\'associazione.');
        }

        $formato = $request->formato();
        $query = $this->queryFiltrata($request);
        $totale = (clone $query)->count();

        if ($totale === 0) {
            return redirect()
                ->route('tessere.index', $request->only(['anno', 'search', 'stato']))
                ->with('warning', 'Nessuna tessera da stampare con i filtri selezionati.');
        }

        if ($totale > self::MAX_TESSERE_IN_CODA) {
            return redirect()
                ->route('tessere.index', $request->only(['anno', 'search', 'stato']))
                ->with('warning', sprintf(
                    'Le tessere da stampare sono %d: se ne possono stampare al massimo %d alla volta. Restringi i filtri (per esempio con la ricerca) e stampa in più volte.',
                    $totale,
                    self::MAX_TESSERE_IN_CODA,
                ));
        }

        Annota::esportazione(Tessera::class, 'Stampa delle tessere', $totale, ['tessere scelte' => $request->validated('ids'), 'ricerca' => $request->validated('search'), 'stato' => ($request->validated('stato') ?? 'all') !== 'all']);

        $tessere = $query
            ->orderBy('soci.cognome')
            ->orderBy('soci.nome')
            ->orderBy('tessere.id')
            ->select('tessere.*');

        if ($totale > self::MAX_TESSERE) {
            // La coda della stampa la elabora solo il cron vero: senza, il
            // cron di riserva dal web non la tocca (un blocco supera il
            // tempo di una richiesta) e la stampa resterebbe in coda per sempre
            if ($this->cronDiRiserva->necessario()) {
                return redirect()
                    ->route('tessere.index', $request->only(['anno', 'search', 'stato']))
                    ->with('warning', sprintf(
                        'Le tessere da stampare sono %d: oltre %d la stampa va in coda e serve il cron, che non risulta attivo. Restringi i filtri e stampa in più volte, oppure configura il cron.',
                        $totale,
                        self::MAX_TESSERE,
                    ));
            }

            /** @var Utente $utente */
            $utente = $request->user();
            $ids = $tessere->toBase()->pluck('tessere.id')->map(fn ($id) => (string) $id)->values()->all();
            $this->coda->avvia($associazione, $utente, $ids, $formato);

            return redirect()
                ->route('tessere.index', $request->only(['anno', 'search', 'stato']))
                ->with('success', sprintf(
                    'Le tessere da stampare sono %d, più di %d: la stampa è in coda. Quando è pronta ricevi una notifica (anche via email) con il link allo ZIP dei PDF, valido %d ore.',
                    $totale,
                    self::MAX_TESSERE,
                    PdfABlocchi::ORE_CONSERVAZIONE_TMP,
                ));
        }

        return $this->stampa->render($associazione, $tessere, $formato);
    }

    /**
     * Download dello ZIP di una stampa in coda: link firmato (middleware
     * signed) e solo per l'utente che l'ha chiesta, nella sua associazione.
     */
    public function scarica(Request $request, string $lotto): BinaryFileResponse
    {
        $manifesto = $this->coda->manifesto($lotto);
        $cartella = $this->coda->cartella($lotto);

        abort_if($manifesto === null || $cartella === null, 404);
        abort_unless(
            $manifesto['utente_id'] === $request->user()?->getAuthIdentifier()
            && $manifesto['associazione_id'] === Tessera::currentAssociazioneId(),
            404,
        );

        $file = $cartella.'/'.basename($manifesto['file']);
        abort_unless(is_file($file), 404, 'La stampa non è ancora pronta o è scaduta.');

        return response()->download($file, basename($manifesto['file']), ['Content-Type' => 'application/zip']);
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

        $query->where('tessere.anno_validita', (int) ($request->validated('anno') ?? AnnoSociale::delTenant()->corrente()));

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
