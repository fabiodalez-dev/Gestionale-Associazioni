<?php

namespace App\Http\Controllers\ApiV1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\StoreApiTokenRequest;
use App\Models\Utente;
use App\Policies\PersonalAccessTokenPolicy;
use App\Services\ApiV1\PermessiApi;
use App\Support\OraItaliana;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Personal access token Sanctum per l'API v1 (miglioramento 23).
 *
 * Ogni utente amministrativo crea e revoca i propri token; le abilities
 * usano la stessa sintassi dei permessi delle chiavi legacy. Gli
 * amministratori vedono e revocano anche i token altrui secondo
 * PersonalAccessTokenPolicy (super_admin: tutti; admin_associazione: utenti
 * della propria associazione, mai super admin né altri tenant).
 */
class ApiTokenController extends Controller
{
    public function __construct(private readonly PersonalAccessTokenPolicy $policy) {}

    /**
     * Pagina "Token API": token di tutti gli utenti gestibili, per la revoca.
     */
    public function index(Request $request): View
    {
        /** @var Utente $utente */
        $utente = $request->user();

        abort_unless($this->policy->viewAny($utente), 403);

        $utentiGestibili = $this->policy->queryUtentiGestibili(Utente::query(), $utente)->select('id');

        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', (new Utente)->getMorphClass())
            ->whereIn('tokenable_id', $utentiGestibili)
            ->with('tokenable')
            ->orderByDesc('created_at')
            ->get();

        return view('api-v1.api-tokens', [
            'tokens' => $tokens,
            'vistaGlobale' => $utente->isSuperAdmin(),
        ]);
    }

    public function store(StoreApiTokenRequest $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();

        $scadenza = $request->validated('scadenza');

        // Nessun token senza scadenza: se non indicata vale la durata massima
        // (la FormRequest rifiuta già date oltre il limite).
        $scadenzaEffettiva = $scadenza
            ? Carbon::parse($scadenza)->endOfDay()
            : OraItaliana::giorno()->addDays(StoreApiTokenRequest::SCADENZA_MASSIMA_GIORNI)->endOfDay();

        $token = $utente->createToken(
            $request->validated('nome'),
            PermessiApi::ordina($request->validated('abilities')),
            $scadenzaEffettiva
        );

        return redirect()
            ->route('api-keys.index')
            ->with('success', 'Token creato con successo. Copialo ora: non sarà più visibile.')
            ->with('nuovo_token', $token->plainTextToken);
    }

    public function edit(Request $request, string $tokenId): View
    {
        $token = $this->proprio($request, $tokenId);

        return view('api-v1.modifica-credenziale', [
            'titolo' => 'Modifica token personale',
            'azione' => route('api-tokens.update', $token->id),
            'nome' => $token->name,
            'campo' => 'abilities',
            'selezionati' => $token->abilities ?? [],
            'globale' => StoreApiTokenRequest::globale($request->user()),
            'scadenza' => $token->expires_at?->format('Y-m-d'),
            'scadenzaMassima' => $this->scadenzaMassima($token)->format('Y-m-d'),
        ]);
    }

    public function update(Request $request, string $tokenId): RedirectResponse
    {
        $token = $this->proprio($request, $tokenId);
        $massima = $this->scadenzaMassima($token);
        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(PermessiApi::assegnabili(StoreApiTokenRequest::globale($request->user())))],
            'scadenza' => ['nullable', 'date', 'after:'.OraItaliana::oggi()->toDateString(), 'before_or_equal:'.$massima->toDateString()],
        ], ['scadenza.before_or_equal' => 'Un token dura al massimo '.StoreApiTokenRequest::SCADENZA_MASSIMA_GIORNI.' giorni dalla creazione: fino al '.$massima->format('d/m/Y').'.'] + (new StoreApiTokenRequest)->messages());

        $prima = ['nome' => $token->name, 'permessi' => $token->abilities, 'scadenza' => $token->expires_at?->toDateString()];
        $token->forceFill([
            'name' => $dati['nome'],
            'abilities' => PermessiApi::ordina($dati['abilities']),
            'expires_at' => isset($dati['scadenza']) ? Carbon::parse($dati['scadenza'])->endOfDay() : $massima,
        ])->save();

        // Il modello di Sanctum non lascia traccia da solo: la riga è della persona che lo usa
        activity('sicurezza')->causedBy($request->user())->performedOn($token->tokenable)
            ->withProperties(['prima' => $prima, 'dopo' => ['nome' => $token->name, 'permessi' => $token->abilities, 'scadenza' => $token->expires_at?->toDateString()]])
            ->log('Modificato un token personale dell\'API');

        return redirect()->route('api-keys.index')->with('success', 'Token aggiornato. Vale subito, il segreto resta lo stesso.');
    }

    /** Solo il proprietario: chi amministra può revocare un token altrui, non dargli altri permessi. */
    private function proprio(Request $request, string $tokenId): PersonalAccessToken
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente, 403);

        /** @var PersonalAccessToken */
        return $utente->tokens()->whereKey($tokenId)->firstOrFail();
    }

    /** Dalla creazione, non dalla modifica: altrimenti lo stesso segreto non scadrebbe mai. */
    private function scadenzaMassima(PersonalAccessToken $token): Carbon
    {
        $massima = Carbon::parse($token->created_at)->addDays(StoreApiTokenRequest::SCADENZA_MASSIMA_GIORNI)->endOfDay();

        return $token->expires_at !== null && $token->expires_at->gt($massima) ? Carbon::parse($token->expires_at) : $massima;
    }

    public function destroy(Request $request, string $tokenId): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();

        /** @var PersonalAccessToken|null $token */
        $token = PersonalAccessToken::query()->find($tokenId);

        // Token inesistente (già revocato, doppio click): stesso esito di prima
        if ($token === null) {
            return redirect()
                ->route('api-keys.index')
                ->with('success', 'Token revocato.');
        }

        abort_unless($this->policy->revoca($utente, $token), 403);

        $proprio = $token->tokenable_type === $utente->getMorphClass()
            && (string) $token->tokenable_id === (string) $utente->getKey();

        $token->delete();

        // I propri token si revocano dalla pagina "Chiavi API", quelli altrui
        // dalla pagina "Token API"
        return redirect()
            ->route($proprio ? 'api-keys.index' : 'api-tokens.index')
            ->with('success', 'Token revocato.');
    }
}
