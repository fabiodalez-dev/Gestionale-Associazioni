<?php

namespace App\Http\Controllers\ApiV1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\StoreApiKeyRequest;
use App\Http\Requests\ApiV1\StoreApiTokenRequest;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Utente;
use App\Services\ApiV1\PermessiApi;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Pagina amministrativa "Chiavi API" (parità legacy pages/api_keys.php §2).
 *
 * Visibilità per ruolo:
 * - super_admin senza associazione selezionata → tutte le chiavi (globali prima);
 * - super_admin con associazione selezionata → chiavi del tenant + globali;
 * - admin_associazione / operatore → solo chiavi della propria associazione.
 */
class ApiKeyController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', ApiKey::class);

        /** @var Utente $utente */
        $utente = $request->user();
        $tenant = $this->tenantCorrente($utente);

        $query = ApiKey::query()->with('associazione:id,nome');

        if ($utente->isSuperAdmin()) {
            if ($tenant !== null) {
                $query->where(fn ($q) => $q->whereNull('associazione_id')->orWhere('associazione_id', $tenant));
            }
            // Senza tenant selezionato: tutte (vista globale)
        } else {
            $query->where('associazione_id', $tenant ?? '__nessuna__');
        }

        $chiavi = $query
            ->orderByRaw('CASE WHEN associazione_id IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('created_at')
            ->get();

        return view('api-v1.api-keys', [
            'chiavi' => $chiavi,
            'tokenGlobale' => StoreApiTokenRequest::globale($utente),
            'vistaGlobale' => $utente->isSuperAdmin() && $tenant === null,
            'tokens' => $utente->tokens()->orderByDesc('created_at')->get(),
        ]);
    }

    public function store(StoreApiKeyRequest $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $tenant = $this->tenantCorrente($utente);

        $isGlobale = $utente->isSuperAdmin() && $request->boolean('globale');

        if (! $isGlobale && $tenant === null) {
            return back()
                ->withInput()
                ->with('error', 'Seleziona un\'associazione prima di creare una chiave non globale.');
        }

        // 256 bit esadecimali. In tabella finiscono solo hash sha256 e prefisso
        // (mutator di ApiKey): la chiave in chiaro si mostra una volta sola,
        // via flash, nella pagina di arrivo.
        $chiave = ApiKey::generaChiave();

        ApiKey::create([
            'associazione_id' => $isGlobale ? null : $tenant,
            // Flag esplicito: associazione_id NULL da solo non rende globale
            'globale' => $isGlobale,
            'api_key' => $chiave,
            'nome' => $request->validated('nome'),
            'permessi' => PermessiApi::ordina($request->validated('permessi')),
            'attiva' => true,
            'scadenza' => $request->validated('scadenza') ?: null,
        ]);

        return redirect()
            ->route('api-keys.index')
            ->with('success', 'Chiave API creata con successo. Copiala ora: non sarà più visibile per intero.')
            ->with('nuova_chiave', $chiave);
    }

    public function edit(ApiKey $apiKey): View
    {
        $this->authorize('update', $apiKey);

        return view('api-v1.modifica-credenziale', [
            'titolo' => 'Modifica chiave API',
            'azione' => route('api-keys.update', $apiKey),
            'nome' => $apiKey->nome,
            'campo' => 'permessi',
            'selezionati' => $apiKey->permessi ?? [],
            'globale' => $apiKey->isGlobale(),
            'scadenza' => $apiKey->scadenza?->format('Y-m-d'),
            'scadenzaMassima' => null,
        ]);
    }

    /** Il segreto, l'associazione e l'ambito non cambiano mai: solo nome, permessi e scadenza. */
    public function update(Request $request, ApiKey $apiKey): RedirectResponse
    {
        $this->authorize('update', $apiKey);
        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'scadenza' => ['nullable', 'date'],
            'permessi' => ['required', 'array', 'min:1'],
            'permessi.*' => ['string', Rule::in(PermessiApi::assegnabili($apiKey->isGlobale()))],
        ], (new StoreApiKeyRequest)->messages());

        $apiKey->update(['nome' => $dati['nome'], 'permessi' => PermessiApi::ordina($dati['permessi']), 'scadenza' => $dati['scadenza'] ?? null]);

        return redirect()->route('api-keys.index')->with('success', 'Chiave API aggiornata. Vale subito, il segreto resta lo stesso.');
    }

    public function toggle(Request $request, ApiKey $apiKey): RedirectResponse
    {
        $this->authorize('update', $apiKey);

        $apiKey->update(['attiva' => ! $apiKey->attiva]);

        return redirect()
            ->route('api-keys.index')
            ->with('success', $apiKey->attiva ? 'Chiave attivata.' : 'Chiave disattivata.');
    }

    public function destroy(Request $request, ApiKey $apiKey): RedirectResponse
    {
        $this->authorize('delete', $apiKey);

        $apiKey->delete();

        return redirect()
            ->route('api-keys.index')
            ->with('success', 'Chiave API eliminata.');
    }

    /**
     * Tenant su cui opera la pagina: per il super admin l'associazione
     * selezionata in sessione; per gli altri SOLO la propria associazione
     * (niente fallback alla sessione, che potrebbe essere rimasta da un
     * collegamento precedente: senza associazione → null, accesso negato).
     */
    private function tenantCorrente(Utente $utente): ?string
    {
        if ($utente->isSuperAdmin()) {
            return session('associazione_id');
        }

        return $utente->associazione_id ?: null;
    }
}
