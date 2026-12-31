<?php

namespace App\Http\Controllers\FrontendPubblico\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\FrontendPubblico\Account\CancellaAccountRequest;
use App\Models\Accesso;
use App\Models\Account;
use App\Models\Associazione;
use App\Services\Privacy\DatiPersonali;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Privacy GDPR dell'area riservata account:
 * - export JSON completo dei propri dati, gli stessi di DatiPersonali (accesso e portabilità);
 * - cancellazione con conferma password → Account::anonimizza()
 *   (le prenotazioni restano intatte, scollegate dall'identità).
 */
class PrivacyAccountController extends Controller
{
    public function show(Request $request, Associazione $associazione): View
    {
        /** @var Account $account */
        $account = $request->user('account');

        return view('pubblico.account.privacy', [
            'associazione' => $associazione,
            'account' => $account,
        ]);
    }

    /**
     * GET /a/{slug}/account/privacy/export — download JSON dei dati.
     */
    public function export(Request $request, Associazione $associazione, DatiPersonali $datiPersonali): JsonResponse
    {
        /** @var Account $account */
        $account = $request->user('account');

        Gate::forUser($account)->authorize('export', $account);

        // Gli stessi dati dell'archivio via email: un elenco scritto qui a mano resterebbe indietro
        return response()
            ->json($datiPersonali->account($account), 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Content-Disposition', 'attachment; filename="dati-account-'.$associazione->slug.'.json"');
    }

    /**
     * POST /a/{slug}/account/privacy/cancella — anonimizzazione GDPR
     * con conferma password, poi logout e ritorno alla home pubblica.
     */
    public function cancella(CancellaAccountRequest $request, Associazione $associazione): RedirectResponse
    {
        /** @var Account $account */
        $account = $request->user('account');

        Gate::forUser($account)->authorize('anonimizza', $account);

        $account->anonimizza();

        Auth::guard('account')->logout();
        // L'uscita ha appena scritto un'altra riga con IP e browser
        Accesso::cancellaDi($account);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('pubblico.home.show', ['associazione' => $associazione->slug])
            ->with('success', __('Il tuo account è stato cancellato. I dati personali sono stati anonimizzati.'));
    }
}
