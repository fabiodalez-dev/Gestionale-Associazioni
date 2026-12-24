<?php

namespace App\Http\Controllers\Comunicazione;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Lettera;
use App\Models\Quota;
use App\Models\Riunione;
use App\Services\Lettere\LettereService;
use App\Services\Soci\DestinatariSoci;
use App\Services\Stampa\FoglioEtichette;
use App\Services\Struttura\LogoAssociazione;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Lettere su carta, etichette e consegna a mano: da sole, per i solleciti di
 * un anno (?solleciti=2027) o per la convocazione di una riunione (?riunione=).
 */
class LetteraController extends Controller
{
    public function __construct(private readonly LettereService $lettere) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Lettera::class);
        $riunione = $this->riunione($request->query('riunione'));
        $anno = $this->annoSolleciti($request->query('solleciti'));

        return view('comunicazione.lettere.index', [
            'elenco' => Lettera::query()->with('creataDa')->withCount('destinatari')->latest()->paginate(20),
            'riunione' => $riunione,
            'solleciti' => $anno,
            'oggetto' => match (true) {
                $riunione !== null => 'Convocazione: '.$riunione->titolo,
                $anno !== null => "Quota associativa {$anno}",
                default => '',
            },
            'testo' => match (true) {
                $riunione !== null => $this->testoConvocazione($riunione),
                $anno !== null => "Gentile {NOME} {COGNOME},\n\ndai nostri registri la quota associativa {$anno} di {IMPORTO} risulta ancora da versare.\nSe hai già pagato, ignora questa lettera.\n\nCordiali saluti\n{NOME_ASSOCIAZIONE}",
                default => "Gentile {NOME} {COGNOME},\n\n\n\nCordiali saluti\n{NOME_ASSOCIAZIONE}",
            },
        ]);
    }

    public function store(Request $request, DestinatariSoci $destinatari): RedirectResponse
    {
        Gate::authorize('create', Lettera::class);
        $dati = $request->validate([
            'oggetto' => ['required', 'string', 'max:200'],
            'testo' => ['required', 'string', 'max:10000'],
            'riunione_id' => ['nullable', 'uuid'],
            'solleciti' => ['nullable', 'integer', 'between:2000,2100'],
        ]);

        $importi = [];
        if (filled($dati['riunione_id'] ?? null)) {
            $soci = $this->lettere->invitati($this->riunione($dati['riunione_id']) ?? abort(404));
        } elseif (filled($dati['solleciti'] ?? null)) {
            Gate::authorize('viewAny', Quota::class);
            [$soci, $importi] = $this->lettere->morosi((int) $dati['solleciti']);
        } else {
            $soci = $destinatari->scelti($request);
        }

        $lettera = $this->lettere->crea($this->associazione(), $dati['oggetto'], $dati['testo'], $soci, $request->boolean('solo_senza_email'), $request->user()?->id, $importi);

        return redirect()->route('lettere.show', $lettera)->with('success', 'Lettera pronta: scarica i PDF.');
    }

    public function show(Lettera $lettera): View
    {
        Gate::authorize('view', $lettera);
        $destinatari = $this->lettere->destinatari($lettera)->get();

        return view('comunicazione.lettere.show', [
            'lettera' => $lettera,
            'destinatari' => $destinatari,
            'senzaIndirizzo' => $destinatari->filter(fn ($d) => $d->socio !== null && ! LettereService::haIndirizzo($d->socio)),
            'parti' => max(1, (int) ceil($destinatari->count() / LettereService::PER_PARTE)),
            'formati' => FoglioEtichette::elenco(),
        ]);
    }

    public function pdf(Request $request, Lettera $lettera): Response
    {
        Gate::authorize('view', $lettera);
        $parte = (int) ($request->validate(['parte' => ['nullable', 'integer', 'between:1,1000']])['parte'] ?? 1);
        $associazione = $this->associazione();
        $pagine = $this->lettere->pagine($lettera, $associazione, $parte);
        abort_if($pagine->isEmpty(), 404);

        return Pdf::loadView('comunicazione.lettere.lettera-pdf', [
            'lettera' => $lettera,
            'pagine' => $pagine,
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'max-height:18mm; max-width:60mm;'),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->download("lettere-parte-{$parte}.pdf");
    }

    public function etichette(Request $request, Lettera $lettera): Response|RedirectResponse
    {
        Gate::authorize('view', $lettera);
        $dati = $request->validate(['formato' => ['required', Rule::in(FoglioEtichette::codici())], 'salta' => ['nullable', 'integer', 'between:0,23']]);
        $foglio = FoglioEtichette::formato($dati['formato']);
        $fogli = $this->lettere->etichette($lettera, $foglio, (int) ($dati['salta'] ?? 0));
        if ($fogli === []) {
            return back()->with('error', 'Nessun destinatario ha un indirizzo completo.');
        }

        return Pdf::loadView('comunicazione.lettere.etichette-pdf', ['fogli' => $fogli, 'foglio' => $foglio])
            ->setPaper('a4')->setOption('isRemoteEnabled', false)->download('etichette-indirizzi.pdf');
    }

    public function consegna(Lettera $lettera): Response
    {
        Gate::authorize('view', $lettera);

        return Pdf::loadView('comunicazione.lettere.consegna-pdf', [
            'lettera' => $lettera,
            'destinatari' => $this->lettere->destinatari($lettera)->get(),
            'associazione' => $this->associazione(),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->download('elenco-consegna.pdf');
    }

    public function destroy(Lettera $lettera): RedirectResponse
    {
        Gate::authorize('delete', $lettera);
        $lettera->delete();

        return redirect()->route('lettere.index')->with('success', 'Lettera eliminata.');
    }

    private function testoConvocazione(Riunione $riunione): string
    {
        $odg = collect(is_array($riunione->odg) ? $riunione->odg : [])->values()
            ->map(fn (array $punto, int $i) => ($i + 1).'. '.($punto['punto'] ?? ''))->implode("\n");

        return "Gentile {NOME} {COGNOME},\n\nsei invitato/a a: {$riunione->titolo}\n"
            .'Data e ora: '.$riunione->data_ora?->format('d/m/Y H:i')."\n"
            .($riunione->seconda_convocazione_at !== null ? 'Seconda convocazione: '.$riunione->seconda_convocazione_at->format('d/m/Y H:i')."\n" : '')
            .(filled($riunione->luogo) ? "Luogo: {$riunione->luogo}\n" : '')
            .($odg !== '' ? "\nOrdine del giorno:\n{$odg}\n" : '')
            ."\nCordiali saluti\n{NOME_ASSOCIAZIONE}";
    }

    private function riunione(mixed $id): ?Riunione
    {
        $riunione = is_string($id) && $id !== '' ? Riunione::query()->findOrFail($id) : null;
        if ($riunione !== null) {
            Gate::authorize('view', $riunione);
        }

        return $riunione;
    }

    private function annoSolleciti(mixed $anno): ?int
    {
        return is_string($anno) && preg_match('/^20\d\d$/', $anno) === 1 ? (int) $anno : null;
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
