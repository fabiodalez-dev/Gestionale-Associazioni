<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\RiduzioneQuota;
use App\Models\Tutela;
use App\Services\Pagamenti\BonificoQuota;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Quote\CalcoloQuota;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pagina pubblica di pagamento (ex pagamento.php): nessuna autenticazione,
 * l'autorizzazione è il token stesso (64 char hex, scadenza 72h, ridotta
 * a una breve finestra di grazia dopo il pagamento online).
 * Il tenant deriva dalla quota: lookup senza global scope.
 */
class PaginaPagamentoController extends Controller
{
    public function __construct(protected PaymentService $paymentService, private readonly BonificoQuota $bonifico) {}

    public function show(Request $request, string $token): View
    {
        $quota = $this->resolveQuota($token);

        return $this->pagina($request, $quota, [
            'checkout' => route('pagamento.checkout', $token),
            'codice' => route('pagamento.codice', $token),
            'ricevuta' => route('pagamento.ricevuta', $token),
        ]);
    }

    /** @param array{checkout: string, codice: string, ricevuta: string} $link */
    private function pagina(Request $request, Quota $quota, array $link): View
    {
        $config = PaymentGatewaySetting::forTenant($quota->associazione_id);
        $tokenExpired = $this->tokenScaduto($quota);
        $coordinate = $tokenExpired ? null : $this->bonifico->coordinate($quota);

        return view('pagamento.show', [
            'quota' => $quota,
            'socio' => $quota->socio()->withTrashed()->first(),
            'associazione' => $quota->associazione,
            'config' => $config,
            'hasStripe' => $config !== null && $config->isStripeOperational(),
            'hasPayPal' => $config !== null && $config->isPayPalOperational(),
            'hasSatispay' => $config !== null && $config->isSatispayOperational(),
            'valuta' => strtoupper($config->valuta ?? 'EUR'),
            'tokenExpired' => $tokenExpired,
            // A token scaduto la pagina mostra solo "link scaduto": non rivela
            // lo stato della quota né offre la ricevuta (che resta disponibile
            // dall'area riservata e via email)
            'alreadyPaid' => ! $tokenExpired && $quota->isPagata(),
            // result=success è puramente informativo: la conferma reale arriva dal webhook
            'result' => $request->query('result'),
            'link' => $link,
            'codiciAttivi' => RiduzioneQuota::query()->withoutGlobalScopes()->where('associazione_id', $quota->associazione_id)->where('tipo', RiduzioneQuota::CODICE)->where('attiva', true)->exists(),
            'bonifico' => $coordinate,
            'qrBonifico' => $coordinate === null ? null : $this->bonifico->qr($coordinate),
        ]);
    }

    /**
     * POST checkout: avvia il pagamento sul gateway scelto.
     */
    public function checkout(Request $request, string $token): RedirectResponse
    {
        return $this->avviaCheckout($request, $this->resolveQuota($token), 'pagamento.show', ['token' => $token]);
    }

    public function showTutela(Request $request, Associazione $associazione, string $tutela, Quota $quota): View
    {
        $parametri = $this->parametriTutela($request, $associazione, $quota);

        return $this->pagina($request, $quota, [
            'checkout' => route('pubblico.account.tutele.checkout', $parametri),
            'codice' => route('pubblico.account.tutele.codice', $parametri),
            'ricevuta' => route('pubblico.account.tutele.ricevuta', $parametri),
        ]);
    }

    public function checkoutTutela(Request $request, Associazione $associazione, string $tutela, Quota $quota): RedirectResponse
    {
        $parametri = $this->parametriTutela($request, $associazione, $quota);
        $quota->pagataDa((string) $request->user('account')->getAuthIdentifier());

        return $this->avviaCheckout($request, $quota, 'pubblico.account.tutele.pagamento', $parametri);
    }

    public function codice(Request $request, string $token): RedirectResponse
    {
        return $this->applicaCodice($request, $this->resolveQuota($token), 'pagamento.show', ['token' => $token]);
    }

    public function codiceTutela(Request $request, Associazione $associazione, string $tutela, Quota $quota): RedirectResponse
    {
        return $this->applicaCodice($request, $quota, 'pubblico.account.tutele.pagamento', $this->parametriTutela($request, $associazione, $quota));
    }

    /** @param array<string, string> $parametri */
    private function applicaCodice(Request $request, Quota $quota, string $pagina, array $parametri): RedirectResponse
    {
        $dati = $request->validate(['codice' => ['required', 'string', 'max:40']]);
        if (! $this->tokenScaduto($quota) && ! $quota->isPagata()) {
            app(CalcoloQuota::class)->applicaCodice($quota, $dati['codice']);
        }

        return redirect()->route($pagina, $parametri);
    }

    /** @return array{associazione: string, tutela: string, quota: string} */
    private function parametriTutela(Request $request, Associazione $associazione, Quota $quota): array
    {
        $tutela = $request->attributes->get(Tutela::class);
        abort_unless($tutela instanceof Tutela
            && $quota->associazione_id === $associazione->id
            && $quota->socio_id === $tutela->socio_id
            && ($quota->payment_token !== null || $quota->isPagata()), 404);

        return ['associazione' => $associazione->slug, 'tutela' => $tutela->id, 'quota' => $quota->id];
    }

    /** @param array<string, string> $parametri */
    private function avviaCheckout(Request $request, Quota $quota, string $pagina, array $parametri): RedirectResponse
    {
        $validated = $request->validate([
            'gateway' => ['required', 'in:stripe,paypal,satispay'],
        ]);

        // Doppio guard server-side (parità legacy §6.3)
        if ($this->tokenScaduto($quota) || $quota->isPagata()) {
            return redirect()->route($pagina, $parametri);
        }

        if (! CalcoloQuota::checkoutAperto($quota)) {
            return redirect()->route($pagina, $parametri);
        }
        $returnUrl = route($pagina, $parametri + ['result' => 'success']);
        $cancelUrl = route($pagina, $parametri + ['result' => 'cancel']);

        if ($validated['gateway'] === 'stripe') {
            $url = $this->paymentService->createStripeCheckout($quota, $returnUrl, $cancelUrl);

            if ($url !== null) {
                return redirect()->away($url);
            }

            return redirect()->route($pagina, $parametri)
                ->with('checkout_error', __('Errore nella creazione del pagamento Stripe. Riprova.'));
        }

        if ($validated['gateway'] === 'satispay') {
            $url = $this->paymentService->createSatispay($quota, $returnUrl);

            return $url !== null ? redirect()->away($url) : redirect()->route($pagina, $parametri)
                ->with('checkout_error', __('Errore nella creazione del pagamento Satispay. Riprova.'));
        }

        $url = $this->paymentService->createPayPalOrder($quota, $returnUrl, $cancelUrl);

        if ($url !== null) {
            return redirect()->away($url);
        }

        return redirect()->route($pagina, $parametri)
            ->with('checkout_error', __('Errore nella creazione del pagamento PayPal. Riprova.'));
    }

    /**
     * Ricevuta PDF pubblica (disponibile solo a pagamento avvenuto e con
     * token ancora valido: dopo la finestra di grazia post-pagamento la
     * ricevuta, che contiene dati personali, si scarica solo dall'area
     * riservata). È la stessa ricevuta NUMERATA dell'area soci e dell'area
     * amministrativa (f.21): emessa on demand se manca, idempotente.
     */
    public function ricevuta(string $token, RicevutaService $ricevute): Response|RedirectResponse
    {
        $quota = $this->resolveQuota($token);

        if ($this->tokenScaduto($quota) || ! $quota->isPagata()) {
            return redirect()->route('pagamento.show', ['token' => $token]);
        }

        $ricevuta = $ricevute->emettiPerQuota($quota);

        if ($ricevuta === null) {
            return redirect()->route('pagamento.show', ['token' => $token]);
        }

        return response($ricevute->pdfContent($ricevuta), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$ricevute->nomeFile($ricevuta).'"',
        ]);
    }

    protected function tokenScaduto(Quota $quota): bool
    {
        return $quota->payment_token_expires !== null && $quota->payment_token_expires->isPast();
    }

    /**
     * Lookup per token senza filtro tenant (il tenant deriva dalla quota).
     * Il formato token è già garantito dal vincolo di rotta [a-fA-F0-9]{64}.
     */
    protected function resolveQuota(string $token): Quota
    {
        /** @var Quota|null $quota */
        $quota = Quota::allTenants()
            ->where('payment_token', strtolower($token))
            ->first();

        abort_if($quota === null, 404, 'Link di pagamento non trovato o non valido.');

        return $quota;
    }
}
