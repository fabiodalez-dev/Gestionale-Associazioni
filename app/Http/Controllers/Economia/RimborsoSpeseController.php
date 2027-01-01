<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Concerns\ValidaRimborsoSpese;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Economia\DistintaRimborso;
use App\Services\Economia\RimborsiVolontari;
use App\Settings\RimborsiVolontariSettings;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Rimborsi spese dei volontari, lato segreteria: registra le richieste su carta,
 * approva, rifiuta, paga.
 */
class RimborsoSpeseController extends Controller
{
    use AuthorizesRequests;
    use ValidaRimborsoSpese;

    public const METODI = ['bonifico' => 'Bonifico', 'contanti' => 'Contanti', 'satispay' => 'Satispay', 'altro' => 'Altro'];

    public function __construct(private readonly RimborsiVolontari $rimborsi) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', RimborsoSpese::class);

        $stato = $request->query('stato');
        $stato = is_string($stato) && isset(RimborsoSpese::STATI[$stato]) ? $stato : null;

        return view('economia.rimborsi.index', [
            'rimborsi' => RimborsoSpese::query()->with('socio')->when($stato, fn ($q) => $q->where('stato', $stato))->orderByDesc('created_at')->paginate(25)->withQueryString(),
            'conteggi' => RimborsoSpese::query()->selectRaw('stato, count(*) as numero')->groupBy('stato')->pluck('numero', 'stato'),
            'filtro' => $stato,
            'chilometri' => $this->impostazioni(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', RimborsoSpese::class);

        return view('economia.rimborsi.create', [
            'chilometri' => $this->impostazioni(),
            'soci' => $this->volontari()->orderBy('cognome')->orderBy('nome')->get(['id', 'cognome', 'nome', 'numero_socio']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', RimborsoSpese::class);

        $dati = $this->validaSpese($request, [
            'socio_id' => ['required', 'uuid'],
            'modulo' => ['required', 'file', 'mimes:'.AllegatiController::ESTENSIONI, 'max:10240'],
        ], ['socio_id.required' => 'Scegli il volontario.', 'modulo.required' => 'Allega il modulo firmato dal volontario: la dichiarazione sulle spese la fa chi le ha sostenute.']);
        $rimborso = $this->rimborsi->richiedi(
            $this->volontari()->findOrFail($dati['socio_id']),
            $dati['descrizione'],
            array_values($dati['voci']),
            array_values($request->file('file') ?? []),
            $request->file('modulo'),
            (string) $request->user()?->getAuthIdentifier(),
            self::conto($dati),
        );

        return redirect()->route('rimborsi.show', $rimborso)->with('success', 'Rimborso registrato: ora va approvato.');
    }

    public function distinta(RimborsoSpese $rimborso, DistintaRimborso $distinta): Response
    {
        $this->authorize('view', $rimborso);
        abort_unless($rimborso->tipo === RimborsoSpese::TIPO_SPESE, 404);

        return $distinta->risposta($rimborso);
    }

    /** Delibera e tariffa dei rimborsi a chilometri: tutte e due o nessuna. */
    public function chilometri(Request $request): RedirectResponse
    {
        $this->authorize('create', RimborsoSpese::class);

        $this->impostazioni()->aggiorna($request->validate([
            'delibera_km' => ['nullable', 'required_with:tariffa_km', 'string', 'max:200'],
            'tariffa_km' => ['nullable', 'required_with:delibera_km', 'numeric', 'decimal:0,4', 'gt:0', 'max:'.RimborsiVolontariSettings::TARIFFA_MASSIMA],
        ], [], ['delibera_km' => 'estremi della delibera', 'tariffa_km' => 'euro al chilometro']));

        return redirect()->route('rimborsi.index')->with('success', $this->impostazioni()->chilometriAttivi() ? 'Rimborsi a chilometri attivi.' : 'Rimborsi a chilometri spenti.');
    }

    private function impostazioni(): RimborsiVolontariSettings
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'))->impostazioni(RimborsiVolontariSettings::class);
    }

    /** @return Builder<Socio> */
    private function volontari(): Builder
    {
        return Socio::query()->whereNotIn('stato', Socio::STATI_FUORI);
    }

    public function show(RimborsoSpese $rimborso): View
    {
        $this->authorize('view', $rimborso);

        return view('economia.rimborsi.show', ['rimborso' => $rimborso->load(['socio', 'deciso', 'bonificoInCorso.distinta'])]);
    }

    public function decidi(Request $request, RimborsoSpese $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);

        $dati = $request->validate([
            'stato' => ['required', Rule::in([RimborsoSpese::STATO_APPROVATO, RimborsoSpese::STATO_RIFIUTATO])],
            'motivazione' => ['nullable', 'string', 'max:255', 'required_if:stato,'.RimborsoSpese::STATO_RIFIUTATO],
        ], ['motivazione.required_if' => 'Scrivi perché la richiesta è rifiutata.']);
        $this->rimborsi->decidi($rimborso, $dati['stato'], $dati['motivazione'] ?? null, (string) $request->user()?->getAuthIdentifier());

        return redirect()->route('rimborsi.show', $rimborso)->with('success', $dati['stato'] === RimborsoSpese::STATO_APPROVATO ? 'Rimborso approvato.' : 'Rimborso rifiutato.');
    }

    public function iban(Request $request, RimborsoSpese $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);

        $this->rimborsi->scriviConto($rimborso, self::conto($request->validate(self::regoleConto())));

        return redirect()->route('rimborsi.show', $rimborso)->with('success', 'Conto salvato.');
    }

    public function paga(Request $request, RimborsoSpese $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);

        $dati = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'metodo' => ['required', Rule::in(array_keys(self::METODI))],
        ]);
        $this->rimborsi->paga($rimborso, $dati['data'], $dati['metodo'], (string) $request->user()?->getAuthIdentifier());

        return redirect()->route('rimborsi.show', $rimborso)->with('success', 'Pagamento registrato, anche in prima nota.');
    }

    public function annulla(RimborsoSpese $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);

        $this->rimborsi->annullaPagamento($rimborso);

        return redirect()->route('rimborsi.show', $rimborso)->with('success', 'Pagamento annullato.');
    }
}
