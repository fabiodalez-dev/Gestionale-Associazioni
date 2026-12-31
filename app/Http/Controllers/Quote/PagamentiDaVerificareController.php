<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Controller;
use App\Models\PagamentoDaVerificare;
use App\Models\Quota;
use App\Services\Economia\EstrattoContoService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Pagamenti doppi da verificare (issue #62): secondi incassi su quote già
 * pagate. L'operatore decide se sono stati rimborsati (il rimborso si fa a
 * mano dal gateway o in sede), tenuti come credito o archiviati. Il credito
 * entra nell'estratto conto del socio (issue #61) come pagamento.
 */
class PagamentiDaVerificareController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('registraPagamento', new Quota);

        $tutti = $request->boolean('tutti');

        $pagamenti = PagamentoDaVerificare::query()
            ->with(['quota' => fn ($q) => $q->withoutGlobalScope('annullate'), 'socio', 'risoltoDa'])
            ->when(! $tutti, fn ($q) => $q->daVerificare())
            ->orderByDesc('ricevuto_il')
            ->paginate(25)
            ->withQueryString();

        return view('quote.da-verificare', [
            'pagamenti' => $pagamenti,
            'tutti' => $tutti,
        ]);
    }

    public function risolvi(Request $request, string $pagamento, EstrattoContoService $estrattoConto): RedirectResponse
    {
        $this->authorize('registraPagamento', new Quota);

        $dati = $request->validate([
            'esito' => ['required', Rule::in(array_keys(PagamentoDaVerificare::ESITI))],
            'nota' => ['nullable', 'string', 'max:1000'],
        ]);

        // Lock sulla riga: due operatori in contemporanea non si sovrascrivono
        // l'esito, il secondo trova il pagamento già risolto
        $risolto = DB::transaction(function () use ($pagamento, $dati, $request, $estrattoConto): bool {
            $record = PagamentoDaVerificare::query()->lockForUpdate()->findOrFail($pagamento);

            if (! $record->isDaVerificare()) {
                return false;
            }

            $record->forceFill([
                'stato' => $dati['esito'],
                'nota' => filled($dati['nota'] ?? null) ? trim(($record->nota ? $record->nota."\n" : '').$dati['nota']) : $record->nota,
                'risolto_da' => $request->user()?->id,
                'risolto_il' => now(),
            ])->save();

            // Tenuto come credito: il socio lo vede nel suo estratto conto
            $estrattoConto->sincronizzaCredito($record, $request->user()?->id);

            return true;
        });

        if (! $risolto) {
            return back()->with('error', 'Questo pagamento è già stato risolto.');
        }

        return redirect()->route('quote.da-verificare')
            ->with('success', 'Pagamento segnato come "'.PagamentoDaVerificare::ESITI[$dati['esito']].'".');
    }
}
