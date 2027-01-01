<?php

namespace App\Http\Controllers\Registro;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\Quota;
use App\Models\Utente;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Registro\CessazioneNonAmmessaException;
use App\Services\Registro\Morosita;
use App\Services\RegistroAttivita\Annota;
use App\Services\Struttura\LogoAssociazione;
use App\Settings\MorositaSettings;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Decadenza per morosità: regole, preavvisi, bozza di delibera, cessazioni in blocco. */
class MorositaController extends Controller
{
    public function __construct(private readonly Morosita $morosita) {}

    public function index(SollecitoQuoteService $solleciti): View
    {
        $this->consenti('viewAny');
        $regole = $this->regoleAttuali();
        $daAvvisare = $regole->attiva ? $this->morosita->daAvvisare($regole) : collect();

        return view('registro.morosita.index', [
            'regole' => $regole,
            'daAvvisare' => $daAvvisare,
            'solleciti' => $solleciti->statoSolleciti($daAvvisare),
            'avvisate' => $regole->attiva ? $this->morosita->avvisate() : collect(),
            'gestisce' => Gate::allows('create', Cessazione::class),
        ]);
    }

    public function regole(Request $request): RedirectResponse
    {
        $this->consenti('create');
        // Le regole valgono per tutte le sedi
        abort_if(PerimetroSedi::limitato(), 403);
        $dati = $request->validate([
            'giorni_ritardo' => ['required', 'integer', 'between:1,1000'],
            'giorni_termine' => ['required', 'integer', 'between:1,365'],
            'articolo' => ['nullable', 'required_if_accepted:attiva', 'string', 'max:100'],
            'testo' => ['nullable', 'string', 'max:5000'],
        ], ['articolo.required_if_accepted' => 'Scrivi l\'articolo dello statuto che prevede la decadenza.']);
        $this->associazione()->impostazioni(MorositaSettings::class)->aggiorna($dati + ['attiva' => $request->boolean('attiva')]);

        return redirect()->route('morosita.index')->with('success', 'Regole salvate.');
    }

    public function avvisa(Request $request): RedirectResponse
    {
        $this->consenti('create');
        abort_unless($this->regoleAttuali()->attiva, 404);
        $esito = $this->morosita->avvisa($this->associazione(), $this->quote($request), $this->utente($request));
        $lettere = count($esito['lettere']);
        Annota::invio(Quota::class, 'Preavviso di decadenza per morosità', $esito['email']);
        $messaggio = 'Preavvisi per email: '.$esito['email'].'.'.($lettere === 0 ? '' : ' Per chi non riceve email '.($lettere === 1 ? 'c\'è una lettera' : 'ci sono '.$lettere.' lettere').' da stampare in Comunicazione → Lettere ed etichette.');

        return redirect()->route('morosita.index')->with('success', $messaggio);
    }

    public function ritira(Quota $quota): RedirectResponse
    {
        $this->consenti('create');
        $this->morosita->ritira($quota);

        return redirect()->route('morosita.index')->with('success', 'Preavviso ritirato.');
    }

    public function bozza(): Response
    {
        $this->consenti('viewAny');
        $quote = $this->morosita->avvisate()->filter(fn (Quota $q) => Morosita::termineScaduto($q));
        abort_if($quote->isEmpty(), 404);
        $associazione = $this->associazione();

        Annota::esportazione(Quota::class, 'Bozza della delibera di decadenza', $quote->count());

        return Pdf::loadView('registro.morosita.delibera-pdf', [
            'perSocio' => $quote->groupBy('socio_id'),
            'associazione' => $associazione,
            'regole' => $this->regoleAttuali(),
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4')->download('bozza-delibera-decadenza.pdf');
    }

    public function delibera(Request $request): RedirectResponse
    {
        $this->consenti('create');
        abort_unless($this->regoleAttuali()->attiva, 404);
        $dati = $request->validate([
            'delibera_numero' => ['required', 'string', 'max:50'],
            'delibera_data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'data' => ['required', 'date_format:Y-m-d', 'after_or_equal:delibera_data', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], [], ['delibera_numero' => 'numero della delibera', 'delibera_data' => 'data della delibera', 'data' => 'decorrenza']);
        try {
            $numero = $this->morosita->delibera($this->quote($request), $dati, $this->utente($request));
        } catch (CessazioneNonAmmessaException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('cessazioni.index')->with('success', $numero === 1 ? 'Registrata una cessazione per decadenza.' : "Registrate {$numero} cessazioni per decadenza.");
    }

    /** Servono insieme i soci (cessazioni) e le quote. */
    private function consenti(string $azione): void
    {
        Gate::authorize($azione, Cessazione::class);
        Gate::authorize('viewAny', Quota::class);
    }

    /** @return list<string> */
    private function quote(Request $request): array
    {
        return array_values($request->validate([
            'quote' => ['required', 'array', 'min:1', 'max:1000'],
            'quote.*' => ['uuid', 'distinct'],
        ], ['quote.required' => 'Scegli almeno una quota.'])['quote']);
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }

    private function regoleAttuali(): MorositaSettings
    {
        return $this->associazione()->impostazioni(MorositaSettings::class);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
