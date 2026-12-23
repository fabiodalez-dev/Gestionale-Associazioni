<?php

namespace App\Http\Controllers\ApiV1;

use App\Http\Controllers\Controller;
use App\Jobs\ConsegnaWebhook;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Webhook in uscita dell'associazione.
 */
class WebhookController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', WebhookUscita::class);

        return view('api-v1.webhook', ['webhook' => WebhookUscita::query()->orderBy('nome')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', WebhookUscita::class);

        $segreto = 'whsec_'.Str::random(40);
        $webhook = WebhookUscita::create($this->valida($request) + ['segreto' => $segreto]);

        return redirect()->route('webhook.show', $webhook)->with('segreto', $segreto);
    }

    public function show(WebhookUscita $webhook): View
    {
        $this->authorize('update', $webhook);

        return view('api-v1.webhook-dettaglio', ['webhook' => $webhook, 'consegne' => $webhook->consegne()->orderByDesc('created_at')->paginate(25)]);
    }

    public function update(Request $request, WebhookUscita $webhook): RedirectResponse
    {
        $this->authorize('update', $webhook);

        // Per spegnerlo basta togliere la spunta, anche se il dominio non esiste più
        $attivo = $request->boolean('attivo');
        $webhook->update($this->valida($request, $attivo) + ['attivo' => $attivo]);

        return redirect()->route('webhook.show', $webhook)->with('success', 'Webhook salvato.');
    }

    public function destroy(WebhookUscita $webhook): RedirectResponse
    {
        $this->authorize('delete', $webhook);

        $webhook->delete();

        return redirect()->route('webhook.index')->with('success', 'Webhook eliminato.');
    }

    public function segreto(WebhookUscita $webhook): RedirectResponse
    {
        $this->authorize('update', $webhook);

        $segreto = 'whsec_'.Str::random(40);
        $webhook->update(['segreto' => $segreto]);

        return redirect()->route('webhook.show', $webhook)->with('segreto', $segreto);
    }

    public function prova(WebhookUscita $webhook, WebhookInUscita $servizio): RedirectResponse
    {
        $this->authorize('update', $webhook);

        $servizio->accoda($webhook->associazione_id, $webhook->id, 'prova', ['messaggio' => 'Prova dal gestionale']);

        return redirect()->route('webhook.show', $webhook)->with('success', 'Prova in partenza: tra poco vedi qui l\'esito.');
    }

    public function riprova(WebhookUscita $webhook, WebhookConsegna $consegna): RedirectResponse
    {
        $this->authorize('update', $webhook);
        abort_unless($consegna->webhook_id === $webhook->id && $consegna->stato === 'fallita', 404);

        $consegna->update(['stato' => 'in_attesa']);
        ConsegnaWebhook::dispatch($consegna->id);

        return redirect()->route('webhook.show', $webhook)->with('success', 'Nuovo tentativo in partenza.');
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request, bool $attivo = true): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'url' => ['required', 'url:https', 'max:500', function (string $campo, mixed $valore, \Closure $errore) use ($attivo): void {
                if ($attivo && WebhookInUscita::indirizzi((string) $valore) === null) {
                    $errore('Serve un indirizzo pubblico, raggiungibile da internet.');
                }
            }],
            'eventi' => ['required', 'array', 'min:1'],
            'eventi.*' => ['string', 'distinct', Rule::in(array_keys(WebhookUscita::EVENTI))],
        ], ['eventi.required' => 'Scegli almeno un evento.', 'url.url' => 'Serve un indirizzo che inizia con https://.'], ['url' => 'indirizzo']);
    }
}
