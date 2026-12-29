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

        return view('api-v1.webhook-dettaglio', ['webhook' => $webhook, 'consegne' => $webhook->consegne()->orderByDesc('created_at')->paginate(25), 'daRiprovare' => $webhook->consegne()->daRiprovare()->count()]);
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

    /** Un evento simulato va solo a un indirizzo di prova: a quello vero farebbe partire il lavoro vero. */
    public function prova(Request $request, WebhookUscita $webhook, WebhookInUscita $servizio): RedirectResponse
    {
        $this->authorize('update', $webhook);

        $dati = $request->validate([
            'evento' => ['sometimes', 'required', 'string', Rule::in(['prova', ...array_keys(WebhookUscita::EVENTI)])],
            'url_prova' => [Rule::requiredIf($request->input('evento', 'prova') !== 'prova'), 'nullable', 'url:https', 'max:500', $this->indirizzoAmmesso(...)],
        ], ['url_prova.required' => 'Per simulare un evento serve un indirizzo di prova.', 'url_prova.url' => 'Serve un indirizzo che inizia con https://.'], ['url_prova' => 'indirizzo di prova']);
        $url = $dati['url_prova'] ?? null;
        $ferma = match (true) {
            ! $webhook->associazione?->attiva => 'L\'associazione è disattivata: non parte niente.',
            $url === null && ! $webhook->attivo => 'Il webhook è spento: accendilo o indica un indirizzo di prova.',
            default => null,
        };
        $esito = $ferma === null ? $servizio->prova($webhook, $dati['evento'] ?? 'prova', $url) : ['codice' => null, 'errore' => $ferma];

        return redirect()->route('webhook.show', $webhook)->withInput($request->only('evento', 'url_prova'))
            ->with($esito['errore'] === null ? 'success' : 'error', $esito['errore'] ?? 'Prova consegnata: il server ha risposto '.$esito['codice'].'.');
    }

    public function riprovaTutte(WebhookUscita $webhook, WebhookInUscita $servizio): RedirectResponse
    {
        $this->authorize('update', $webhook);
        if (! $webhook->attivo) {
            return redirect()->route('webhook.show', $webhook)->with('error', 'Il webhook è spento: accendilo prima di riprovare.');
        }
        $rimesse = $servizio->riprovaTutte($webhook);

        return redirect()->route('webhook.show', $webhook)->with('success', $rimesse === 0 ? 'Niente da riprovare.' : 'Nuovo tentativo in partenza. Consegne: '.$rimesse.'.');
    }

    public function riprova(WebhookUscita $webhook, WebhookConsegna $consegna): RedirectResponse
    {
        $this->authorize('update', $webhook);
        abort_unless($consegna->webhook_id === $webhook->id && $consegna->stato === 'fallita', 404);

        $consegna->update(['stato' => 'in_attesa']);
        ConsegnaWebhook::dispatch($consegna->id);

        return redirect()->route('webhook.show', $webhook)->with('success', 'Nuovo tentativo in partenza.');
    }

    private function indirizzoAmmesso(string $campo, mixed $valore, \Closure $errore): void
    {
        if (! WebhookInUscita::ammesso((string) $valore)) {
            $errore('Serve un indirizzo pubblico, raggiungibile da internet.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request, bool $attivo = true): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'url' => ['required', 'url:https', 'max:500', ...($attivo ? [$this->indirizzoAmmesso(...)] : [])],
            'eventi' => ['required', 'array', 'min:1'],
            'eventi.*' => ['string', 'distinct', Rule::in(array_keys(WebhookUscita::EVENTI))],
        ], ['eventi.required' => 'Scegli almeno un evento.', 'url.url' => 'Serve un indirizzo che inizia con https://.'], ['url' => 'indirizzo']);
    }
}
