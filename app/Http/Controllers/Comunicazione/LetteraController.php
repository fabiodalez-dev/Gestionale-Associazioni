<?php

namespace App\Http\Controllers\Comunicazione;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Lettera;
use App\Models\Quota;
use App\Models\Riunione;
use App\Models\Tessera;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Lettere\LettereService;
use App\Services\RegistroAttivita\Annota;
use App\Services\Rinnovi\CampagnaRinnoviService;
use App\Services\Soci\DestinatariSoci;
use App\Services\Stampa\FoglioEtichette;
use App\Services\Struttura\AssembleaService;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\AnnoSociale;
use App\Settings\BonificoSettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Lettere su carta, etichette e consegna a mano: da sole, per i solleciti di
 * un anno (?solleciti=2027), per la campagna rinnovi dell'anno in corso
 * (?rinnovi=1) o per la convocazione di una riunione (?riunione=).
 */
class LetteraController extends Controller
{
    public function __construct(private readonly LettereService $lettere) {}

    public function index(Request $request, CampagnaRinnoviService $campagna): View
    {
        Gate::authorize('viewAny', Lettera::class);
        $riunione = $this->riunione($request->query('riunione'));
        $anno = $this->annoSolleciti($request->query('solleciti'));
        $rinnovi = $request->boolean('rinnovi') && Gate::allows('create', Tessera::class) ? AnnoSociale::per($this->associazione()) : null;
        $annoRinnovi = $rinnovi !== null ? $campagna->annoScelto($this->associazione(), $request->query('anno')) : 0;

        $annoScritto = $anno !== null ? AnnoSociale::per($this->associazione())->scritto($anno) : null;

        // La riga del bonifico solo se le coordinate ci sono: altrimenti resterebbe vuota
        $bonifico = $this->associazione()->impostazioni(BonificoSettings::class)->attivo ? "\n{BONIFICO}" : '';

        return view('comunicazione.lettere.index', [
            'elenco' => Lettera::query()->with('creataDa')->withCount('destinatari')->latest()->paginate(20),
            'riunione' => $riunione,
            'solleciti' => $anno,
            'annoSolleciti' => $annoScritto,
            'rinnovi' => $rinnovi?->etichetta($annoRinnovi),
            'annoRinnovi' => $annoRinnovi,
            'oggetto' => match (true) {
                $riunione !== null => 'Convocazione: '.$riunione->titolo,
                $anno !== null => "Quota associativa {$annoScritto}",
                $rinnovi !== null => 'Rinnovo tesseramento '.$rinnovi->etichetta($annoRinnovi),
                default => '',
            },
            'testo' => match (true) {
                $riunione !== null => $this->testoConvocazione($riunione),
                $anno !== null => "Gentile {NOME} {COGNOME},\n\ndai nostri registri la quota associativa {$annoScritto} di {IMPORTO} risulta ancora da versare.{$bonifico}\nSe hai già pagato, ignora questa lettera.\n\nCordiali saluti\n{NOME_ASSOCIAZIONE}",
                $rinnovi !== null => "Gentile {NOME} {COGNOME},\n\nè tempo di rinnovare il tesseramento per ".$rinnovi->conArticolo($annoRinnovi).".\nLa quota è di {IMPORTO}.{$bonifico}\n\nCordiali saluti\n{NOME_ASSOCIAZIONE}",
                default => "Gentile {NOME} {COGNOME},\n\n\n\nCordiali saluti\n{NOME_ASSOCIAZIONE}",
            },
        ]);
    }

    public function store(Request $request, DestinatariSoci $destinatari, CampagnaRinnoviService $campagna, AssembleaService $assemblee, SollecitoQuoteService $solleciti): RedirectResponse
    {
        Gate::authorize('create', Lettera::class);
        $dati = $request->validate([
            'oggetto' => ['required', 'string', 'max:200'],
            'testo' => ['required', 'string', 'max:10000'],
            'riunione_id' => ['nullable', 'uuid'],
            'solleciti' => ['nullable', 'integer', 'between:2000,2100'],
            'rinnovi' => ['nullable', 'boolean'],
            'anno' => ['nullable', 'integer', 'between:2000,2100'],
        ]);
        $associazione = $this->associazione();
        $soloSenzaEmail = $request->boolean('solo_senza_email');

        $importi = [];
        $quote = [];
        if (filled($dati['riunione_id'] ?? null)) {
            $riunione = $this->riunione($dati['riunione_id']) ?? abort(404);
            if ($riunione->isAssemblea() && $riunione->aventi_diritto_at === null) {
                // Come la convocazione via email: l'elenco si calcola se manca
                if ($riunione->stato !== Riunione::STATO_PIANIFICATA || Gate::denies('update', $riunione)) {
                    throw ValidationException::withMessages(['chi' => 'L\'elenco degli aventi diritto non è ancora stato calcolato: fallo dalla pagina della riunione.']);
                }
                $assemblee->generaAventiDiritto($riunione);
            }
            $soci = $this->lettere->invitati($riunione);
        } elseif ($request->boolean('rinnovi')) {
            // Crea le quote dell'anno: stesso permesso della campagna via email
            Gate::authorize('create', Tessera::class);
            $anno = (int) ($dati['anno'] ?? AnnoSociale::per($associazione)->inCorso());
            if (! in_array($anno, $campagna->anni($associazione), true)) {
                throw ValidationException::withMessages(['chi' => 'Per quest\'anno la campagna non è disponibile: riaprila e scegli di nuovo.']);
            }
            $daRinnovare = $campagna->sociDaRinnovare($associazione, $anno);
            [$soci, $importi, $quote] = $this->lettere->daRinnovare($daRinnovare, $anno, $soloSenzaEmail);
            if ($soci->isEmpty() && $daRinnovare->isNotEmpty()) {
                throw ValidationException::withMessages(['chi' => $soloSenzaEmail ? 'I soci da rinnovare ricevono tutti le email o hanno già pagato: togli la spunta per scrivere anche agli altri.' : 'I soci da rinnovare hanno già pagato.']);
            }
        } elseif (filled($dati['solleciti'] ?? null)) {
            Gate::authorize('viewAny', Quota::class);
            [$soci, $importi, $quote] = $this->lettere->morosi((int) $dati['solleciti']);
        } else {
            $soci = $destinatari->scelti($request);
        }

        $lettera = $this->lettere->crea($associazione, $dati['oggetto'], $dati['testo'], $soci, $soloSenzaEmail, $request->user()?->id, $importi, $quote);
        if (filled($dati['solleciti'] ?? null) && $importi !== [] && ! $request->boolean('rinnovi')) {
            $solleciti->tracciaLettera($lettera, (int) $dati['solleciti']);
        }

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
            'partiConsegna' => max(1, (int) ceil($destinatari->count() / LettereService::RIGHE_PER_PARTE)),
        ]);
    }

    public function pdf(Request $request, Lettera $lettera): Response
    {
        Gate::authorize('view', $lettera);
        $parte = (int) ($request->validate(['parte' => ['nullable', 'integer', 'between:1,1000']])['parte'] ?? 1);
        $associazione = $this->associazione();
        $pagine = $this->lettere->pagine($lettera, $associazione, $parte);
        abort_if($pagine->isEmpty(), 404);

        Annota::esportazione($lettera, "Lettere, parte {$parte}", $pagine->count());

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
        $dati = $request->validate(['formato' => ['required', Rule::in(FoglioEtichette::codici())], 'salta' => ['nullable', 'integer', 'between:0,23'], 'parte' => ['nullable', 'integer', 'between:1,1000']]);
        $foglio = FoglioEtichette::formato($dati['formato']);
        $fogli = $this->lettere->etichette($lettera, $foglio, (int) ($dati['salta'] ?? 0), $parte = (int) ($dati['parte'] ?? 1));
        if ($fogli === []) {
            return back()->with('error', $parte > 1 ? 'Le etichette finiscono prima di questa parte.' : 'Nessun destinatario ha un indirizzo completo.');
        }

        Annota::esportazione($lettera, "Etichette, parte {$parte}");

        return Pdf::loadView('comunicazione.lettere.etichette-pdf', ['fogli' => $fogli, 'foglio' => $foglio])
            ->setPaper('a4')->setOption('isRemoteEnabled', false)->download("etichette-parte-{$parte}.pdf");
    }

    public function consegna(Request $request, Lettera $lettera): Response
    {
        Gate::authorize('view', $lettera);
        $parte = (int) ($request->validate(['parte' => ['nullable', 'integer', 'between:1,1000']])['parte'] ?? 1);
        $destinatari = $this->lettere->destinatari($lettera)->forPage($parte, LettereService::RIGHE_PER_PARTE)->get();
        abort_if($parte > 1 && $destinatari->isEmpty(), 404);

        Annota::esportazione($lettera, "Elenco di consegna, parte {$parte}", $destinatari->count());

        return Pdf::loadView('comunicazione.lettere.consegna-pdf', [
            'lettera' => $lettera,
            'destinatari' => $destinatari,
            'associazione' => $this->associazione(),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->download("elenco-consegna-parte-{$parte}.pdf");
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
            .'Data e ora: '.$riunione->data_ora->format('d/m/Y H:i')."\n"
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
