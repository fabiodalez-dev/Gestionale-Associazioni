<?php

namespace App\Http\Middleware\ApiV1;

use App\Models\ApiKey;
use App\Models\Utente;
use App\Services\Accesso\LogSicurezza;
use App\Services\Accesso\ObbligoDoppioFattore;
use App\Services\ApiV1\ApiClientContext;
use App\Services\ApiV1\CredenzialeApi;
use App\Services\ApiV1\PermessiApi;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticazione REST API v1 con doppio meccanismo (miglioramento 23):
 *
 * 1. Chiave legacy `api_keys` (generata dalla pagina Chiavi API, 64 caratteri
 *    esadecimali) passata come `Authorization: Bearer {key}` oppure come header
 *    `X-API-Key: {key}`. In tabella c'è solo l'hash sha256: il lookup confronta
 *    l'hash della chiave presentata, mai il valore in chiaro.
 *    Chiave scopata (associazione_id valorizzato) o globale (flag `globale`
 *    con associazione_id NULL, solo super_admin); una chiave con
 *    associazione_id NULL senza flag è orfana e viene rifiutata.
 * 2. Personal access token Sanctum (`Authorization: Bearer {id}|{token}`) con
 *    abilities nella stessa sintassi dei permessi legacy (`soci:read`, `*`, …).
 *    Il separatore `|` del formato Sanctum distingue i due meccanismi.
 *
 * Codici errore con parità legacy: auth_missing, auth_invalid, key_disabled,
 * association_disabled, key_expired, permission_denied. In più
 * two_factor_required, se l'associazione chiede il doppio fattore al
 * proprietario del token e il tempo per attivarlo è finito.
 *
 * Uso: ->middleware(['throttle:api-v1', AuthenticateApiV1::class.':soci:read'])
 * (il throttle va PRIMA, così anche i tentativi falliti sono limitati).
 * Con due permessi (':iscrizioni:read,iscrizioni:write') basta averne uno.
 * Il contesto autenticato è in $request->attributes->get('api_client').
 *
 * Modalità facoltativa (AuthenticateApiV1::class.':opzionale', issue #75):
 * senza alcuna credenziale la richiesta passa senza `api_client`; se una
 * credenziale è presente viene validata come sempre (senza permesso
 * specifico), quindi un token sbagliato risponde 401/403 invece di ricadere
 * in silenzio sulla risposta pubblica.
 */
class AuthenticateApiV1
{
    /**
     * Ruoli ammessi per modulo quando i permessi spatie non sono seedati:
     * gli stessi delle Policy web (SocioPolicy e RichiestaIscrizionePolicy ricadono su admin/operatore,
     * QuotaPolicy e TesseraPolicy non hanno fallback). Gli admin passano
     * comunque prima della verifica.
     *
     * @var array<string, list<string>>
     */
    private const RUOLI_FALLBACK = [
        'soci' => [Utente::RUOLO_OPERATORE],
        'iscrizioni' => [Utente::RUOLO_OPERATORE],
        'attivita' => Utente::RUOLI,
    ];

    /** Parametro del middleware che rende facoltativa l'autenticazione. */
    public const OPZIONALE = 'opzionale';

    public function handle(Request $request, Closure $next, ?string $permesso = null, ?string $oppure = null): Response
    {
        $bearer = $request->bearerToken();
        $headerKey = $request->header('X-API-Key');

        $opzionale = $permesso === self::OPZIONALE;
        if ($opzionale) {
            $permesso = null;
        }

        if (($bearer === null || $bearer === '') && ($headerKey === null || $headerKey === '')) {
            if ($opzionale) {
                return $next($request);
            }

            return $this->error(
                401,
                'auth_missing',
                'Autenticazione richiesta. Invia la chiave con header "Authorization: Bearer {api_key}" oppure "X-API-Key: {api_key}".'
            );
        }

        // Bearer nel formato Sanctum ({id}|{token}): personal access token
        if (is_string($bearer) && $bearer !== '' && str_contains($bearer, '|')) {
            return $this->autenticaSanctum($request, $next, $bearer, $permesso, $oppure);
        }

        // Altrimenti chiave legacy (Bearer o X-API-Key), cercata per hash.
        // Nessuna chiave legittima supera i 255 caratteri: input abnormi
        // vengono respinti senza nemmeno calcolare l'hash.
        $legacyKey = is_string($bearer) && $bearer !== '' ? $bearer : $headerKey;

        if (strlen($legacyKey) > 255) {
            return $this->error(401, 'auth_invalid', 'API key non valida.');
        }

        return $this->autenticaApiKey($request, $next, $legacyKey, $permesso, $oppure);
    }

    private function autenticaApiKey(Request $request, Closure $next, string $token, ?string $permesso, ?string $oppure): Response
    {
        /** @var ApiKey|null $apiKey */
        $apiKey = ApiKey::query()->with('associazione:id,nome,attiva')->perChiave($token)->first();

        if (! $apiKey) {
            return $this->error(401, 'auth_invalid', 'API key non valida.');
        }

        if (! $apiKey->attiva) {
            return $this->error(403, 'key_disabled', 'API key disattivata.');
        }

        // Chiave senza associazione ma non globale (orfana, es. associazione
        // eliminata): mai trattata come globale cross-tenant
        if ($apiKey->associazione_id === null && ! $apiKey->isGlobale()) {
            return $this->error(403, 'association_disabled', 'Questa API key non è collegata ad alcuna associazione attiva.');
        }

        // Chiave scopata con associazione disattivata (le globali saltano il check)
        if (! $apiKey->isGlobale() && ! $apiKey->associazione?->attiva) {
            return $this->error(403, 'association_disabled', 'L\'associazione collegata a questa API key non è attiva.');
        }

        // La chiave è valida per tutto il giorno della data di scadenza
        if ($apiKey->scadenza !== null && $apiKey->scadenza->lt(OraItaliana::giorno())) {
            return $this->error(403, 'key_expired', 'API key scaduta.');
        }

        $context = new ApiClientContext(
            associazioneId: $apiKey->associazione_id,
            permessi: $apiKey->permessi ?? [],
            globale: $apiKey->isGlobale(),
            credenziale: new CredenzialeApi(CredenzialeApi::CHIAVE, (string) $apiKey->id, (string) $apiKey->nome),
        );

        if ($oppure !== null && ! $context->hasPermesso((string) $permesso) && $context->hasPermesso($oppure)) {
            $permesso = $oppure;
        }

        if ($permesso !== null && ! $context->hasPermesso($permesso)) {
            return $this->error(403, 'permission_denied', "Permesso '{$permesso}' non concesso a questa API key.");
        }

        // Touch ultimo_utilizzo fire-and-forget, senza eventi/audit log
        try {
            ApiKey::query()->whereKey($apiKey->id)->update(['ultimo_utilizzo' => now()]);
        } catch (\Throwable $e) {
            report($e);
        }

        $request->attributes->set('api_client', $context);
        $request->attributes->set('api_key', $apiKey);

        return $next($request);
    }

    /**
     * Autenticazione con token Sanctum: oltre alle abilities del token
     * verifica che il proprietario abbia davvero il permesso richiesto.
     */
    private function autenticaSanctum(Request $request, Closure $next, string $bearer, ?string $permesso, ?string $oppure): Response
    {
        $accessToken = PersonalAccessToken::findToken($bearer);

        if (! $accessToken) {
            return $this->error(401, 'auth_invalid', 'Token non valido.');
        }

        if ($accessToken->expires_at !== null && $accessToken->expires_at->isPast()) {
            return $this->error(403, 'key_expired', 'Token scaduto.');
        }

        // Scadenza massima di sistema (config sanctum.expiration, in minuti)
        // per i token senza expires_at: chi ha una scadenza propria (tutti i
        // token creati dal pannello, e quelli preesistenti dopo il backfill
        // della migration) segue quella.
        $scadenzaMinuti = config('sanctum.expiration');

        if ($accessToken->expires_at === null
            && is_numeric($scadenzaMinuti) && (int) $scadenzaMinuti > 0
            && $accessToken->created_at !== null
            && $accessToken->created_at->copy()->addMinutes((int) $scadenzaMinuti)->isPast()) {
            return $this->error(403, 'key_expired', 'Token scaduto.');
        }

        $utente = $accessToken->tokenable;

        if (! $utente instanceof Utente || ! $utente->puoEntrare()) {
            return $this->error(403, 'key_disabled', 'Token disattivato.');
        }

        // Tenant del token: l'associazione dell'utente; i super_admin senza
        // associazione hanno token globali cross-tenant.
        if (! $utente->isSuperAdmin() && empty($utente->associazione_id)) {
            return $this->error(403, 'key_disabled', 'Token non utilizzabile: utente senza associazione.');
        }

        $associazione = $utente->associazione_id ? $utente->associazione : null;

        if ($utente->associazione_id && ! $associazione?->attiva) {
            return $this->error(403, 'association_disabled', 'L\'associazione collegata a questo token non è attiva.');
        }

        // Il token non aggira il doppio fattore chiesto dall'associazione
        if (app(ObbligoDoppioFattore::class)->bloccato($utente)) {
            return $this->error(403, 'two_factor_required', 'Il proprietario del token deve prima attivare il doppio fattore dal suo profilo.');
        }

        $context = new ApiClientContext(
            associazioneId: $utente->associazione_id ?: null,
            permessi: $accessToken->abilities ?? [],
            // Solo un super_admin senza associazione ha un token globale
            globale: $utente->isSuperAdmin() && empty($utente->associazione_id),
            credenziale: new CredenzialeApi(CredenzialeApi::TOKEN, (string) $accessToken->getKey(), (string) $accessToken->name),
        );

        if ($oppure !== null && ! $context->hasPermesso((string) $permesso) && $context->hasPermesso($oppure)) {
            $permesso = $oppure;
        }

        if ($permesso !== null && ! $context->hasPermesso($permesso)) {
            return $this->error(403, 'permission_denied', "Permesso '{$permesso}' non concesso a questo token.");
        }

        // Le abilities del token non possono superare i permessi del proprietario
        // (ruoli spatie): un volontario non modifica i soci via API solo perché
        // si è creato un token con soci:write, e chi perde un ruolo perde anche
        // l'accesso API corrispondente.
        if ($permesso !== null && ! self::proprietarioHaPermesso($utente, $permesso)) {
            return $this->error(403, 'permission_denied', "Il proprietario del token non ha il permesso '{$permesso}'.");
        }

        try {
            $accessToken->forceFill(['last_used_at' => now()])->saveQuietly();
        } catch (\Throwable $e) {
            report($e);
        }

        $request->attributes->set('api_client', $context);
        // Perimetro per sede del proprietario del token (PerimetroSedi)
        $request->attributes->set('api_utente', $utente);

        return $next($request);
    }

    /**
     * Permesso API tradotto nel permesso del gestionale (lo dice PermessiApi)
     * e verificato sui ruoli del proprietario del token.
     * Pubblico perché GET /health riporta lo stesso accesso effettivo.
     */
    public static function proprietarioHaPermesso(Utente $utente, string $permesso): bool
    {
        if ($utente->isSuperAdmin() || $utente->isAdminAssociazione()) {
            return true;
        }

        $richiesti = PermessiApi::delProprietario($permesso);
        if ($richiesti === null || $richiesti === false) {
            return $richiesti === null;
        }
        if (PermessiApi::diTutteLeSedi($permesso) && PerimetroSedi::sediDi($utente) !== null) {
            return false;
        }

        foreach ((array) $richiesti as $richiesto) {
            if (! self::haPermesso($utente, $richiesto)) {
                return false;
            }
        }

        return true;
    }

    private static function haPermesso(Utente $utente, string $permessoGestionale): bool
    {
        try {
            return $utente->hasPermissionTo($permessoGestionale);
        } catch (PermissionDoesNotExist) {
            // Permessi non seedati (ambienti legacy): stesso fallback per ruolo
            // delle Policy web (AuthorizesModulePermissions::allowed), non un
            // via libera per chiunque abbia un token
            return in_array($utente->ruolo, self::RUOLI_FALLBACK[strtok($permessoGestionale, '.')] ?? [], true);
        } catch (\Throwable $e) {
            // Qualsiasi altro errore nella verifica: si nega
            report($e);

            return false;
        }
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        LogSicurezza::api($code);

        return response()->json([
            'success' => false,
            'error' => $message,
            'code' => $code,
        ], $status);
    }
}
