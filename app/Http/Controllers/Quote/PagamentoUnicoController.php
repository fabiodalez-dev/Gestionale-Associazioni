<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\PagamentoCumulativo;
use App\Models\PaymentGatewaySetting;
use App\Models\Socio;
use App\Services\Pagamenti\BonificoQuota;
use App\Services\Pagamenti\PagamentiCumulativi;
use App\Support\VersoIlPagamento;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * «Da pagare»: più quote in un pagamento solo. Le stesse pagine servono il
 * socio nella sua area e l'account del sito, che ci trova anche le quote dei
 * minori di cui è tutore. L'associazione nelle firme c'è solo sul sito: serve
 * al binding dello slug.
 */
class PagamentoUnicoController extends Controller
{
    public function __construct(private readonly PagamentiCumulativi $pagamenti, private readonly BonificoQuota $bonifico) {}

    public function index(Request $request, ?Associazione $associazione = null): View
    {
        $chi = $this->chi($request);

        return view('pagamento.da-pagare', $this->comuni($request) + [
            'quote' => $this->pagamenti->pagabili($chi)->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('data_scadenza')->orderBy('id')->limit(200)->get(),
        ]);
    }

    public function store(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $dati = $request->validate(['quote' => ['required', 'array', 'max:'.PagamentiCumulativi::MASSIMO], 'quote.*' => ['string', 'uuid']],
            ['quote.required' => __('Scegli almeno due quote. Per una sola usa «Paga ora».')]);
        $pagamento = $this->pagamenti->prepara($this->chi($request), array_values($dati['quote']));

        return redirect()->to($this->url($request, 'show', $pagamento));
    }

    public function show(Request $request, ?Associazione $associazione = null): View|RedirectResponse
    {
        $chi = $this->chi($request);
        $pagamento = $this->pagamento($request, $chi);
        if ($pagamento->incassato_il === null && ! $this->pagamenti->valido($pagamento, $chi)) {
            return $this->ricomincia($request);
        }
        $config = PaymentGatewaySetting::forTenant($pagamento->associazione_id);
        $coordinate = $this->bonifico->coordinateCumulativo($pagamento);

        return view('pagamento.unico', $this->comuni($request) + [
            'pagamento' => $pagamento,
            'result' => $request->query('result'),
            'valuta' => strtoupper($config->valuta ?? 'EUR'),
            'gateway' => array_keys(array_filter([
                'stripe' => $config?->isStripeOperational(),
                'paypal' => $config?->isPayPalOperational(),
                'satispay' => $config?->isSatispayOperational(),
            ])),
            'bonifico' => $coordinate,
            'qrBonifico' => $coordinate === null ? null : $this->bonifico->qr($coordinate),
        ]);
    }

    public function checkout(Request $request, ?Associazione $associazione = null): RedirectResponse|Response
    {
        $dati = $request->validate(['gateway' => ['required', 'in:stripe,paypal,satispay']]);
        $chi = $this->chi($request);
        $pagamento = $this->pagamento($request, $chi);
        $pagina = $this->url($request, 'show', $pagamento);
        if ($pagamento->incassato_il !== null) {
            return redirect()->to($pagina);
        }
        if (! $this->pagamenti->valido($pagamento, $chi)) {
            return $this->ricomincia($request);
        }
        $url = $this->pagamenti->avvia($pagamento, $chi, $dati['gateway'], $pagina.'?result=success', $pagina.'?result=cancel');

        return $url !== null ? VersoIlPagamento::pagina($url) : redirect()->to($pagina)->with('checkout_error', __('Il pagamento non si è aperto. Riprova.'));
    }

    private function ricomincia(Request $request): RedirectResponse
    {
        return redirect()->to($this->url($request, 'index'))
            ->with('checkout_error', __('Qualcosa è cambiato in una delle quote scelte: scegli di nuovo cosa pagare.'));
    }

    private function chi(Request $request): Account|Socio
    {
        $chi = $request->user($this->pubblico($request) ? 'account' : 'socio');
        abort_unless($chi instanceof Account || $chi instanceof Socio, 403);
        $associazione = $request->route('associazione');
        abort_if($associazione instanceof Associazione && $associazione->id !== $chi->associazione_id, 404);

        return $chi;
    }

    private function pagamento(Request $request, Account|Socio $chi): PagamentoCumulativo
    {
        return $this->pagamenti->di($chi)->with(['righe.socio' => fn ($q) => $q->withoutGlobalScopes()])->findOrFail($request->route('pagamento'));
    }

    private function pubblico(Request $request): bool
    {
        return $request->routeIs('pubblico.*');
    }

    private function url(Request $request, string $azione, ?PagamentoCumulativo $pagamento = null): string
    {
        $associazione = $request->route('associazione');

        return $this->pubblico($request) && $associazione instanceof Associazione
            ? route('pubblico.account.da-pagare.'.$azione, array_filter([$associazione->slug, $pagamento?->id]))
            : route('area-soci.da-pagare.'.$azione, array_filter([$pagamento?->id]));
    }

    /** @return array<string, mixed> */
    private function comuni(Request $request): array
    {
        $chi = $this->chi($request);

        return [
            'layout' => $this->pubblico($request) ? 'pubblico.layouts.app' : 'area-soci.layouts.app',
            'associazione' => $chi->associazione,
            'account' => $chi instanceof Account ? $chi : null,
            'indirizzo' => fn (string $azione, ?PagamentoCumulativo $pagamento = null): string => $this->url($request, $azione, $pagamento),
        ];
    }
}
