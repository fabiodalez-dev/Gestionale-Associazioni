<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\RaccoltaFondi;
use App\Notifications\Economia\RiepilogoDonazioniNotification;
use App\Services\Economia\DonazioneService;
use App\Services\Economia\DonazioniRicorrenti;
use App\Services\Economia\RiepilogoDonazioni;
use App\Services\Economia\TracciatoErogazioni;
use App\Services\Pagamenti\RicevutaService;
use App\Services\RegistroAttivita\Annota;
use App\Settings\DonazioniSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Donazioni lato segreteria: elenco, donazioni ricevute fuori dal sito,
 * rimborsi, donazioni ricorrenti, attestazioni annuali e file per il 730
 * precompilato.
 */
class DonazioneAdminController extends Controller
{
    use AuthorizesRequests;

    /** Metodi di una donazione registrata a mano. */
    public const METODI = ['bonifico' => 'Bonifico', 'carta' => 'Carta', 'assegno' => 'Assegno', 'satispay' => 'Satispay', 'contanti' => 'Contanti'];

    public function __construct(private readonly RiepilogoDonazioni $riepilogo) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Donazione::class);

        $query = Donazione::query()->with('ricevuta')->orderByDesc('created_at');

        $stato = $request->query('stato');

        if (in_array($stato, Donazione::STATI, true)) {
            $query->where('stato', $stato);
        }

        return view('economia.donazioni.index', [
            'donazioni' => $query->paginate(25)->withQueryString(),
            'totalePagate' => (float) Donazione::query()->pagate()->whereNull('rimborsata_il')->sum('importo'),
            'numeroPagate' => Donazione::query()->pagate()->whereNull('rimborsata_il')->count(),
            'filtroStato' => $stato,
            'recapiti' => $request->user()?->vedeRecapiti() === true,
            'raccolte' => RaccoltaFondi::query()->orderByDesc('al')->limit(50)->get(['id', 'nome']),
            'ricorrenti' => DonazioneRicorrente::query()->where('stato', DonazioneRicorrente::STATO_ATTIVA)->withCount('donazioni')->orderBy('created_at')->get(),
        ]);
    }

    public function store(Request $request, DonazioneService $donazioni): RedirectResponse
    {
        $this->authorize('create', Donazione::class);

        [$regole, $messaggi, $nomi] = self::regoleDonatore($request);
        $dati = $request->validate($regole + [
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999'],
            'pagata_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'gateway' => ['required', Rule::in(array_keys(self::METODI))],
        ] + self::regolaRaccolta($this->associazione()->id), $messaggi, $nomi + ['raccolta_id' => 'raccolta fondi', 'gateway' => 'metodo', 'pagata_at' => 'data']);
        $donazioni->registraPagata($dati + ['associazione_id' => $this->associazione()->id], $request->boolean('ricevuta'));

        return redirect()->route('donazioni.index')->with('success', 'Donazione registrata, anche in prima nota.');
    }

    /**
     * Raccolta fondi in cui entra la donazione: facoltativa, dell'associazione indicata.
     *
     * @return array{raccolta_id: list<mixed>}
     */
    public static function regolaRaccolta(string $associazioneId): array
    {
        return ['raccolta_id' => ['nullable', 'uuid', Rule::exists('raccolte_fondi', 'id')->where('associazione_id', $associazioneId)]];
    }

    /**
     * Regole, messaggi e nomi dei campi del donatore, uguali dall'elenco e dall'estratto conto.
     *
     * @return array{array<string, list<string>>, array<string, string>, array<string, string>}
     */
    public static function regoleDonatore(Request $request): array
    {
        $codice = $request->input('donatore_codice_fiscale');
        $request->merge(['donatore_codice_fiscale' => strtoupper((string) preg_replace('/\s+/', '', is_scalar($codice) ? (string) $codice : '')) ?: null]);

        return [[
            'donatore_nome' => ['required', 'string', 'max:150'],
            'donatore_email' => ['nullable', 'email:rfc', 'max:255'],
            'donatore_codice_fiscale' => ['nullable', 'string', 'max:16', 'codice_fiscale'],
            'anonimo' => ['boolean'],
            'no_precompilata' => ['boolean'],
        ], [], ['donatore_nome' => 'donatore', 'donatore_email' => 'email', 'donatore_codice_fiscale' => 'codice fiscale']];
    }

    public function rimborsa(Request $request, Donazione $donazione, DonazioneService $donazioni): RedirectResponse
    {
        $this->authorize('update', $donazione);

        $dati = $request->validate(['data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString(), 'after_or_equal:'.(OraItaliana::di($donazione->pagata_at)?->toDateString() ?? OraItaliana::oggi()->toDateString())]]);
        $donazioni->rimborsa($donazione, $dati['data'], (string) $request->user()?->getAuthIdentifier());

        return redirect()->route('donazioni.index')->with('success', 'Rimborso registrato. Il denaro va restituito dal conto o dal circuito di pagamento.');
    }

    public function fermaRicorrente(DonazioneRicorrente $ricorrenza, DonazioniRicorrenti $ricorrenti): RedirectResponse
    {
        $this->authorize('update', $ricorrenza);

        return $ricorrenti->termina($ricorrenza)
            ? redirect()->route('donazioni.index')->with('success', 'Donazione ricorrente fermata.')
            : redirect()->route('donazioni.index')->withErrors(['ricorrenza' => 'Stripe non ha confermato: riprova o fermala dalla dashboard di Stripe.']);
    }

    public function riepilogo(Request $request, TracciatoErogazioni $tracciato): View
    {
        $this->authorize('create', Donazione::class);

        $anno = $this->anno($request);
        $associazione = $this->associazione();

        return view('economia.donazioni.riepilogo', [
            'anno' => $anno,
            'donatori' => $this->riepilogo->donatori($associazione->id, $anno),
            'associazione' => $associazione,
            'impostazioni' => $associazione->datiDonazioni(),
            'mancanti' => $tracciato->mancanti($associazione),
            'erogazioni' => $tracciato->erogazioni($associazione->id, $anno),
            'rimborsi' => $tracciato->rimborsi($associazione->id, $anno),
        ]);
    }

    /** La segreteria completa il codice fiscale del donatore, dopo averlo verificato. */
    public function donatore(Request $request, Donazione $donazione): RedirectResponse
    {
        $this->authorize('update', $donazione);

        $request->merge(['codice_fiscale' => strtoupper((string) preg_replace('/\s+/', '', (string) $request->input('codice_fiscale')))]);
        $dati = $request->validate(['codice_fiscale' => ['required', 'string', 'max:16', 'codice_fiscale']]);
        $anno = $this->anno($request);
        $donatore = $this->riepilogo->donatore($this->associazione()->id, $anno, $donazione->id);
        abort_if($donatore === null || filled($donatore['codice_fiscale']), 404);
        $donatore['donazioni']->each->update(['donatore_codice_fiscale' => $dati['codice_fiscale']]);

        return redirect()->route('donazioni.riepilogo', ['anno' => $anno])->with('success', 'Codice fiscale salvato.');
    }

    public function attestazione(Request $request, Donazione $donazione): Response
    {
        $this->authorize('update', $donazione);

        $anno = $this->anno($request);
        $associazione = $this->associazione();
        $donatore = $this->riepilogo->donatore($associazione->id, $anno, $donazione->id);
        abort_if($donatore === null, 404);

        return response($this->riepilogo->pdf($associazione, $anno, $donatore), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="donazioni-'.$anno.'.pdf"',
        ]);
    }

    /** Ricevuta numerata di una donazione; se non c'è ancora si emette ora. */
    public function ricevuta(Donazione $donazione, RicevutaService $ricevute): Response|RedirectResponse
    {
        $this->authorize('update', $donazione);

        $ricevuta = $ricevute->emettiPerDonazione($donazione);
        if ($ricevuta === null) {
            return redirect()->route('donazioni.index')->withErrors(['ricevuta' => 'La ricevuta si emette per una donazione pagata, non restituita e con il nome di chi ha donato.']);
        }

        return response($ricevute->pdfContent($ricevuta), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$ricevute->nomeFile($ricevuta).'"',
        ]);
    }

    /** Invia l'attestazione a un donatore, o a tutti quelli con un'email. */
    public function invia(Request $request): RedirectResponse
    {
        $this->authorize('create', Donazione::class);

        $request->validate(['donazione_id' => ['nullable', 'uuid']]);
        $anno = $this->anno($request);
        $associazione = $this->associazione();
        $destinatari = $this->riepilogo->donatori($associazione->id, $anno)
            ->filter(fn (array $d) => filled($d['email']) && (! $request->filled('donazione_id') || $d['id'] === $request->input('donazione_id')));
        foreach ($destinatari as $donatore) {
            Notification::route('mail', $donatore['email'])->notify(new RiepilogoDonazioniNotification($associazione, $anno, $donatore['id']));
        }

        Annota::invio(Donazione::class, "Riepilogo delle donazioni {$anno}", $destinatari->count());

        return redirect()->route('donazioni.riepilogo', ['anno' => $anno])
            ->with('success', $destinatari->count() === 1 ? 'Riepilogo in invio.' : $destinatari->count().' riepiloghi in invio.');
    }

    /** File per il 730 precompilato, da controllare e trasmettere con i programmi dell'Agenzia. */
    public function tracciato(Request $request, TracciatoErogazioni $tracciato): Response|RedirectResponse
    {
        $this->authorize('create', Donazione::class);

        $dati = $request->validate([
            'invio' => ['required', Rule::in([TracciatoErogazioni::ORDINARIO, TracciatoErogazioni::SOSTITUTIVO, TracciatoErogazioni::ANNULLAMENTO])],
            'protocollo' => ['nullable', 'digits_between:1,17', Rule::requiredIf($request->input('invio') !== TracciatoErogazioni::ORDINARIO)],
        ], ['protocollo.required' => 'Serve il protocollo del file già inviato.']);
        $anno = $this->anno($request);
        $associazione = $this->associazione();
        $manca = $tracciato->mancanti($associazione);
        if ($manca !== []) {
            return redirect()->route('donazioni.riepilogo', ['anno' => $anno])->withErrors($manca);
        }

        Annota::esportazione(Donazione::class, 'File delle donazioni per il 730 precompilato', filtri: ['anno' => $anno]);

        return response($tracciato->genera($associazione, $anno, $dati['invio'], (string) ($dati['protocollo'] ?? '')), 200, [
            'Content-Type' => 'text/plain; charset=us-ascii',
            'Content-Disposition' => 'attachment; filename="erogazioni-'.$anno.'.txt"',
        ]);
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);

        $dati = $request->validate([
            'tipologia' => ['required', Rule::in(array_map('strval', array_keys(DonazioniSettings::TIPOLOGIE)))],
            'requisiti' => ['boolean'],
            'ricevute' => ['boolean'],
            'testo_attestazione' => ['nullable', 'string', 'max:2000'],
        ]);
        $associazione->datiDonazioni()->aggiorna(['requisiti' => $request->boolean('requisiti'), 'ricevute' => $request->boolean('ricevute'), 'testo_attestazione' => (string) ($dati['testo_attestazione'] ?? ''), 'tipologia' => $dati['tipologia']]);

        return redirect()->route('donazioni.riepilogo')->with('success', 'Impostazioni salvate.');
    }

    private function anno(Request $request): int
    {
        return min(max((int) $request->input('anno', OraItaliana::oggi()->year - 1), 2017), OraItaliana::oggi()->year);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
