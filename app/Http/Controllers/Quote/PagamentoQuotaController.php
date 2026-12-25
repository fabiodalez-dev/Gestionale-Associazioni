<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Concerns\TornaAlleQuote;
use App\Http\Controllers\Controller;
use App\Http\Requests\Quote\RegistraPagamentoRequest;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Pagamenti\PagamentiCumulativi;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\QuotaGiaPagataException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Registrazione pagamento manuale e generazione link di pagamento pubblico.
 */
class PagamentoQuotaController extends Controller
{
    use AuthorizesRequests;
    use TornaAlleQuote;

    public function __construct(protected PaymentService $paymentService) {}

    /**
     * POST /quote/{quota}/pagamento — registra un pagamento offline,
     * oppure (metodo stripe/paypal) genera il link di pagamento pubblico.
     */
    public function store(RegistraPagamentoRequest $request, Quota $quota): RedirectResponse
    {
        $this->authorize('registraPagamento', $quota);

        $metodo = (string) $request->input('payment_method');
        $data = (string) $request->input('payment_date');

        // Issue #62: conferma esplicita di un secondo pagamento su una quota
        // già pagata. La quota non cambia: nasce un pagamento da verificare.
        if ($quota->isPagata() && $request->boolean('conferma_doppio') && ! $request->isOnlineMethod()) {
            $this->paymentService->registraPagamentoDoppioManuale($quota, $metodo, $data, $request->user());

            return redirect()->route('quote.da-verificare')
                ->with('success', 'Secondo pagamento registrato tra i pagamenti da verificare: la quota non è cambiata.');
        }

        if ($quota->isPagata()) {
            return $this->giaPagata($quota, $metodo, $data);
        }

        if ($request->isOnlineMethod()) {
            return $this->generaLink($quota);
        }

        try {
            $this->paymentService->registerOfflinePayment($quota, $metodo, $data, $request->user(), $request->pagante());
        } catch (QuotaGiaPagataException $e) {
            // Pagata da qualcun altro mentre la pagina era aperta
            return $this->giaPagata($e->quota, $metodo, $data);
        }

        return $this->tornaAlleQuote($quota)->with('success', 'Pagamento registrato con successo.');
    }

    /**
     * POST /soci/{socio}/quote/incassa — più quote del socio e del suo nucleo
     * con un incasso solo: tutte o nessuna, ognuna con ricevuta e movimento.
     */
    public function insieme(RegistraPagamentoRequest $request, Socio $socio): RedirectResponse
    {
        $this->authorize('view', $socio);
        $dati = $request->validate([
            'payment_method' => ['required', Rule::in(RegistraPagamentoRequest::METODI_OFFLINE)],
            'quote' => ['required', 'array', 'min:2', 'max:'.PagamentiCumulativi::MASSIMO],
            'quote.*' => ['string', 'uuid', 'distinct'],
        ], ['quote.required' => 'Scegli almeno due quote.', 'quote.min' => 'Scegli almeno due quote.']);

        try {
            $totale = DB::transaction(function () use ($request, $dati, $socio): float {
                $quote = PagamentiCumulativi::daIncassare($socio)->whereIn('id', $dati['quote'])->orderBy('id')->lockForUpdate()->get();
                if ($quote->count() !== count($dati['quote'])) {
                    throw ValidationException::withMessages(['quote' => 'Una delle quote risulta già pagata o non è più disponibile: non è stato registrato nulla.']);
                }
                foreach ($quote as $quota) {
                    $this->authorize('registraPagamento', $quota);
                    $this->paymentService->registerOfflinePayment($quota, $dati['payment_method'], (string) $request->input('payment_date'), $request->user(), $request->pagante());
                }

                return (float) $quote->sum(fn (Quota $q): float => (float) $q->importo);
            }, 3);
        } catch (QuotaGiaPagataException) {
            throw ValidationException::withMessages(['quote' => 'Una delle quote risulta già pagata: non è stato registrato nulla.']);
        }

        return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'quote-tessere'])
            ->with('success', count($dati['quote']).' quote pagate, in tutto € '.number_format($totale, 2, ',', '.').'.');
    }

    /**
     * Rifiuto con i dettagli del pagamento già registrato (data, metodo,
     * ricevuta) e i dati per il pulsante "Registra comunque".
     */
    protected function giaPagata(Quota $quota, string $metodo, string $data): RedirectResponse
    {
        $ricevuta = $quota->ricevuta()->first();

        $dettagli = 'pagata il '.($quota->data_pagamento?->format('d/m/Y') ?? '—')
            .' ('.($quota->metodo_pagamento ?: 'metodo non indicato').')'
            .($ricevuta !== null ? ', ricevuta n. '.$ricevuta->numero_completo : '');

        return $this->tornaAlleQuote($quota)
            ->with('error', 'Questa quota risulta già pagata: '.$dettagli.'.')
            ->with('pagamento_doppio', [
                'quota_id' => $quota->id,
                'dettagli' => $dettagli,
                'payment_method' => $metodo,
                'payment_date' => $data,
            ]);
    }

    /**
     * POST /quote/{quota}/payment-link — genera il token e mostra il link copiabile.
     */
    public function paymentLink(Request $request, Quota $quota): RedirectResponse
    {
        $this->authorize('registraPagamento', $quota);

        if ($quota->isPagata()) {
            return $this->tornaAlleQuote($quota)->with('error', 'Questa quota risulta già pagata.');
        }

        return $this->generaLink($quota);
    }

    protected function generaLink(Quota $quota): RedirectResponse
    {
        // Check forte (§10.5 spec): il link viene generato solo se almeno
        // un gateway è completamente configurato (non il check debole legacy)
        $config = PaymentGatewaySetting::forTenant($quota->associazione_id);

        if ($config === null || ! $config->hasOperationalGateway()) {
            return $this->tornaAlleQuote($quota)
                ->with('error', 'Nessun metodo di pagamento online configurato. Configura Stripe, PayPal o Satispay nelle impostazioni pagamenti.');
        }

        $this->paymentService->generatePaymentToken($quota);
        $link = $this->paymentService->paymentUrl($quota->refresh());

        return $this->tornaAlleQuote($quota)
            ->with('success', 'Link pagamento generato: '.$link)
            ->with('payment_link', $link);
    }
}
