<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\RimborsoSpese;
use App\Services\Economia\RimborsiVolontari;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Rimborsi spese dei volontari, lato segreteria: approva, rifiuta, paga.
 */
class RimborsoSpeseController extends Controller
{
    use AuthorizesRequests;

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
        ]);
    }

    public function show(RimborsoSpese $rimborso): View
    {
        $this->authorize('view', $rimborso);

        return view('economia.rimborsi.show', ['rimborso' => $rimborso->load(['socio', 'deciso'])]);
    }

    public function decidi(Request $request, RimborsoSpese $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);

        $dati = $request->validate([
            'stato' => ['required', Rule::in([RimborsoSpese::STATO_APPROVATO, RimborsoSpese::STATO_RIFIUTATO])],
            'motivazione' => ['nullable', 'string', 'max:255', 'required_if:stato,'.RimborsoSpese::STATO_RIFIUTATO],
        ], ['motivazione.required_if' => 'Scrivi perché la richiesta è rifiutata.']);
        abort_unless(in_array($rimborso->stato, [RimborsoSpese::STATO_RICHIESTO, RimborsoSpese::STATO_APPROVATO], true), 403);
        $rimborso->update($dati + ['deciso_da' => $request->user()?->getAuthIdentifier(), 'deciso_il' => now()]);

        return redirect()->route('rimborsi.show', $rimborso)->with('success', $dati['stato'] === RimborsoSpese::STATO_APPROVATO ? 'Rimborso approvato.' : 'Rimborso rifiutato.');
    }

    public function paga(Request $request, RimborsoSpese $rimborso): RedirectResponse
    {
        $this->authorize('update', $rimborso);

        $dati = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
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
