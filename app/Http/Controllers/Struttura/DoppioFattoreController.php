<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Accesso\AzzeraDoppioFattore;
use App\Services\Accesso\SenzaPassword;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** «Azzera doppio fattore» da Utenti amministratori e da Ruoli e permessi (#515). */
class DoppioFattoreController extends Controller
{
    use ConfermaIdentita;

    public function __construct(private readonly AzzeraDoppioFattore $azzera) {}

    public function conferma(Request $request, Utente $utente, SenzaPassword $senzaPassword): View|RedirectResponse
    {
        Gate::authorize('azzeraDoppioFattore', $utente);
        if (! $this->azzera->serve($utente)) {
            return $this->nienteDaFare($request, $utente);
        }
        /** @var Utente $chi */
        $chi = $request->user();

        return view('struttura.doppio-fattore', [
            'utente' => $utente,
            'elenco' => $this->elenco($request),
            'puoConfermare' => $chi->hasEnabledTwoFactorAuthentication() || $senzaPassword->bastaSenzaCodice($chi),
        ]);
    }

    public function azzera(Request $request, Utente $utente): RedirectResponse
    {
        Gate::authorize('azzeraDoppioFattore', $utente);
        /** @var Utente $chi */
        $chi = $request->user();
        if (! $this->azzera->serve($utente)) {
            return $this->nienteDaFare($request, $utente);
        }
        $this->confermaPrivilegi($request, $chi);
        $this->azzera->esegui($utente, $chi);

        return redirect()->route($this->elenco($request))
            ->with('success', 'Doppio fattore di '.$utente->nome_completo.' azzerato: ora entra senza codice e può riattivarlo dal profilo.');
    }

    private function nienteDaFare(Request $request, Utente $utente): RedirectResponse
    {
        return redirect()->route($this->elenco($request))->with('error', $utente->nome_completo.' non ha il doppio fattore attivo.');
    }

    /** L'elenco da cui arriva chi può vederlo. */
    private function elenco(Request $request): string
    {
        return $request->user()?->can('viewAny', Utente::class) ? 'amministratori.index' : 'ruoli.index';
    }
}
