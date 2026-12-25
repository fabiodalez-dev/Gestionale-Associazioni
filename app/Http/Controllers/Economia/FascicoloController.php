<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Esportazione;
use App\Models\RendicontoCassa;
use App\Models\Utente;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\FascicoloEsercizio;
use App\Services\Sistema\CronDiRiserva;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Fascicolo dell'esercizio, per il revisore o il consulente. Password e codice si chiedono ogni volta. */
class FascicoloController extends Controller
{
    use ConfermaIdentita;

    /** Esercizi proposti, dal corrente all'indietro. */
    private const ESERCIZI = 6;

    public function __construct(private readonly FascicoloEsercizio $servizio) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', RendicontoCassa::class);
        $utente = $this->utente($request);
        $calendario = CalendarioEsercizi::delTenant();
        $fascicoli = Esportazione::query()->where('tipo', Esportazione::FASCICOLO)
            // Chi amministra vede chi ha preso cosa; gli altri solo le proprie richieste
            ->when(! $utente->isAdminAssociazione() && ! $utente->isSuperAdmin(), fn ($q) => $q->where('utente_id', $utente->id))
            ->latest()->limit(20)->get();

        return view('economia.fascicolo.index', [
            'calendario' => $calendario,
            'esercizi' => $this->esercizi($calendario),
            'fascicoli' => $fascicoli,
            'utente' => $utente,
            'vede' => $this->servizio->vede($utente),
        ]);
    }

    public function store(Request $request, CronDiRiserva $cron): RedirectResponse
    {
        Gate::authorize('viewAny', RendicontoCassa::class);
        // La coda degli archivi la elabora solo il cron vero, come per l'esportazione completa
        if ($cron->necessario()) {
            return redirect()->route('fascicolo.index')->with('error', 'Per preparare il fascicolo serve il cron, che non risulta attivo. Chiedi all\'amministratore di configurarlo.');
        }
        $associazione = $this->associazione();
        $dati = $request->validate([
            'anno' => ['required', 'integer', Rule::in($this->esercizi(CalendarioEsercizi::per($associazione)))],
            'modello' => ['required', Rule::in(['D', 'E'])],
        ], [], ['anno' => 'esercizio']);
        $utente = $this->utente($request);
        $this->confermaIdentita($request, $utente);

        $fascicolo = $this->servizio->avvia($associazione, $utente, (int) $dati['anno'], $dati['modello'] === 'E' ? 'E' : 'D');
        $this->registra($utente, $fascicolo, 'esportazione', 'Fascicolo dell\'esercizio richiesto');

        return redirect()->route('fascicolo.index')->with('success', 'Fascicolo in preparazione: ti scriviamo quando è pronto.');
    }

    public function scarica(Request $request, Esportazione $esportazione): BinaryFileResponse
    {
        Gate::authorize('viewAny', RendicontoCassa::class);
        $utente = $this->utente($request);
        // Solo chi l'ha chiesto: il contenuto dipende dai suoi permessi
        abort_unless($esportazione->tipo === Esportazione::FASCICOLO && $esportazione->utente_id === $utente->id && $esportazione->scaricabile(), 404);
        abort_unless($this->servizio->consentito($esportazione, $utente), 403);
        $this->confermaIdentita($request, $utente);

        $numero = (int) $request->input('parte', 1);
        $parti = $esportazione->parti ?? [];
        abort_unless(isset($parti[$numero - 1]), 404);
        $this->registra($utente, $esportazione, 'scaricato', 'Fascicolo dell\'esercizio scaricato', ['parte' => $numero]);

        $associazione = $this->associazione();
        $esercizio = str_replace('/', '-', CalendarioEsercizi::per($associazione)->etichetta((int) $esportazione->anno));

        return response()->download(
            Storage::disk('local')->path($esportazione->cartella().'/'.$parti[$numero - 1]['nome']),
            'fascicolo-'.$esercizio.'-'.str($associazione->nome)->slug()->limit(60, '').(count($parti) > 1 ? '-'.$numero.'-di-'.count($parti) : '').'.zip',
            ['Content-Type' => 'application/zip'],
        );
    }

    /** @return list<int> */
    private function esercizi(CalendarioEsercizi $calendario): array
    {
        return range($calendario->corrente(), $calendario->corrente() - self::ESERCIZI + 1);
    }

    /** @param  array<string, mixed>  $altro */
    private function registra(Utente $utente, Esportazione $fascicolo, string $evento, string $testo, array $altro = []): void
    {
        activity('accessi')->causedBy($utente)->performedOn($fascicolo)->event($evento)
            ->withProperties(['associazione_id' => $fascicolo->associazione_id, 'esercizio' => $fascicolo->anno] + $altro)->log($testo);
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
