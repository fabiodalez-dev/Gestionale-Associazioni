<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\PaymentGatewaySetting;
use App\Models\RimborsoPrenotazione;
use App\Models\Utente;
use App\Services\Prenotazioni\RimborsiOnline;
use App\Services\Prenotazioni\RimborsiPrenotazioni;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Rimborsi degli eventi annullati o rinviati: l'elenco di ciò che resta da
 * restituire e la chiusura, che scrive l'uscita in prima nota.
 */
class RimborsoPrenotazioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly RimborsiPrenotazioni $rimborsi,
        private readonly RimborsiOnline $online,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', RimborsoPrenotazione::class);
        $stato = array_key_exists($request->string('stato')->value(), RimborsoPrenotazione::STATI) ? $request->string('stato')->value() : RimborsoPrenotazione::DA_FARE;

        return view('economia.rimborsi-prenotazioni.index', [
            'rimborsi' => RimborsoPrenotazione::query()->where('stato', $stato)
                ->with(['evento:id,titolo,data_evento,deleted_at', 'prenotazione.account' => fn ($q) => $q->withTrashed(), 'prenotazione.socioTutelato', 'pagamento', 'chiusoDa'])
                ->when($stato === RimborsoPrenotazione::DA_FARE, fn ($q) => $q->orderBy('created_at'), fn ($q) => $q->orderByDesc('chiuso_at'))
                ->orderBy('id')->paginate(50)->withQueryString(),
            'stato' => $stato,
            'gateway' => PaymentGatewaySetting::forTenant((string) session('associazione_id')),
            'conteggi' => RimborsoPrenotazione::query()->selectRaw('stato, count(*) as numero, sum(importo) as totale')->groupBy('stato')->get()->keyBy('stato'),
        ]);
    }

    public function fatto(Request $request, RimborsoPrenotazione $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);
        $pagato = $rimborso->pagatoIl();
        $dati = $request->validate([
            'rimborsato_il' => array_filter(['required', 'date', 'before_or_equal:'.OraItaliana::oggi()->toDateString(), $pagato !== null ? 'after_or_equal:'.$pagato->toDateString() : null]),
            'metodo' => ['required', Rule::in(array_keys(RimborsoPrenotazione::METODI))],
            'nota' => ['nullable', 'string', 'max:255'],
        ], ['rimborsato_il.after_or_equal' => 'La data del rimborso non può essere prima di quella del pagamento.'], ['rimborsato_il' => 'data del rimborso']);
        /** @var Utente $utente */
        $utente = $request->user();
        $movimento = $this->rimborsi->segnaFatto($rimborso, $dati['rimborsato_il'], $dati['metodo'], $dati['nota'] ?? null, $utente);

        return back()->with('success', 'Rimborso segnato come fatto: uscita in prima nota al '.$movimento->data->format('d/m/Y').'.');
    }

    public function nonDovuto(Request $request, RimborsoPrenotazione $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);
        $dati = $request->validate(['nota' => ['required', 'string', 'max:255']], ['nota.required' => 'Scrivi perché il rimborso non è dovuto.']);
        /** @var Utente $utente */
        $utente = $request->user();
        $this->rimborsi->nonDovuto($rimborso, $dati['nota'], $utente);

        return back()->with('success', 'Rimborso chiuso come non dovuto.');
    }

    /** Chiede il rimborso al gateway con cui si era pagato: il denaro parte subito. */
    public function online(Request $request, RimborsoPrenotazione $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);
        /** @var Utente $utente */
        $utente = $request->user();

        return $this->comeEFinito($this->online->avvia($rimborso, $utente));
    }

    public function controlla(RimborsoPrenotazione $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);

        return $this->comeEFinito($this->online->controlla($rimborso));
    }

    public function nonPartito(Request $request, RimborsoPrenotazione $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);
        /** @var Utente $utente */
        $utente = $request->user();
        $this->online->nonPartito($rimborso, $utente);

        return back()->with('success', 'Segnato come non partito: puoi richiederlo o restituire il denaro in un altro modo.');
    }

    private function comeEFinito(RimborsoPrenotazione $rimborso): RedirectResponse
    {
        if ($rimborso->stato === RimborsoPrenotazione::FATTO) {
            return back()->with('success', 'Rimborso fatto: uscita scritta in prima nota.');
        }

        return match ($rimborso->online_stato) {
            RimborsoPrenotazione::ONLINE_IN_CORSO => back()->with('success', 'Rimborso accettato, non ancora concluso: lo controlliamo ogni ora.'),
            RimborsoPrenotazione::ONLINE_RESTITUITO => back()->with('warning', 'Il denaro è stato restituito. '.$rimborso->online_messaggio),
            RimborsoPrenotazione::ONLINE_RIFIUTATO => back()->with('error', $rimborso->online_messaggio),
            default => back()->with('warning', trim($rimborso->online_messaggio.' Il rimborso è da verificare: non ripeterlo prima di aver controllato.')),
        };
    }
}
