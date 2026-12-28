<?php

namespace App\Services\Accesso;

use App\Services\ApiV1\WebhookInUscita;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Dialogo con un provider OpenID Connect (#304): discovery, codice con PKCE e
 * ID token. L'unica classe che esce verso il provider. «userinfo» non si
 * chiama: l'identità sta nel token firmato, l'email è solo descrittiva.
 */
class ClienteOidc
{
    private const MINUTI_CACHE = 10;

    /** Algoritmi accettati per tipo di chiave: solo firme asimmetriche, mai HS* o «none». */
    private const ALGORITMI = [
        'RSA' => ['RS256', 'RS384', 'RS512', 'PS256'],
        'P-256' => ['ES256'],
        'P-384' => ['ES384'],
        'Ed25519' => ['EdDSA'],
    ];

    /** Pagina del provider a cui mandare la persona. */
    public function indirizzo(string $issuer, string $clientId, string $ritorno, string $stato, string $nonce, string $verifica, bool $diNuovo = false): string
    {
        $pagina = $this->scoperta($issuer)['authorization_endpoint'];

        return $pagina.(str_contains($pagina, '?') ? '&' : '?').http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $ritorno,
            'scope' => 'openid email',
            'state' => $stato,
            'nonce' => $nonce,
            'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $verifica, true)),
            'code_challenge_method' => 'S256',
        ] + ($diNuovo ? ['prompt' => 'login', 'max_age' => 0] : []), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Scambia il codice e verifica l'ID token (OIDC Core §3.1.3.7). Il nonce lo
     * confronta chi l'ha creato.
     *
     * @return array<string, mixed>
     */
    public function dichiarazioni(string $issuer, string $clientId, ?string $segreto, string $ritorno, string $codice, string $verifica): array
    {
        $scoperta = $this->scoperta($issuer);
        $dati = ['grant_type' => 'authorization_code', 'code' => $codice, 'redirect_uri' => $ritorno, 'code_verifier' => $verifica];
        $richiesta = $this->richiesta($scoperta['token_endpoint'])->asForm();
        if ($segreto === null) {
            $dati['client_id'] = $clientId;
        } elseif (in_array('client_secret_basic', $scoperta['metodi'], true)) {
            // RFC 6749 §2.3.1: i due valori si codificano prima di unirli
            $richiesta->withBasicAuth(urlencode($clientId), urlencode($segreto));
        } else {
            $dati += ['client_id' => $clientId, 'client_secret' => $segreto];
        }

        $token = $this->json($richiesta->post($scoperta['token_endpoint'], $dati), 'token')['id_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Il provider OpenID Connect non ha restituito l\'ID token.');
        }

        return $this->verifica($token, $issuer, $clientId, $scoperta['jwks_uri']);
    }

    /**
     * Vero se il server può collegarsi all'indirizzo: https verso un host
     * pubblico, oppure un host interno ammesso nel .env.
     */
    public static function raggiungibile(string $url): bool
    {
        return self::opzioni($url) !== null;
    }

    /**
     * @return array{authorization_endpoint: string, token_endpoint: string, jwks_uri: string, metodi: list<string>}
     */
    private function scoperta(string $issuer): array
    {
        return Cache::remember('oidc:scoperta:'.hash('sha256', $issuer), now()->addMinutes(self::MINUTI_CACHE), function () use ($issuer): array {
            // La barra finale fa parte dell'issuer (Authentik): si toglie solo qui
            $url = rtrim($issuer, '/').'/.well-known/openid-configuration';
            $dati = $this->json($this->richiesta($url)->get($url), 'discovery');
            if (($dati['issuer'] ?? null) !== $issuer) {
                throw new RuntimeException('L\'issuer dichiarato dal provider OpenID Connect non coincide con quello configurato.');
            }
            $indirizzi = [];
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $campo) {
                $valore = $dati[$campo] ?? null;
                if (! is_string($valore) || filter_var($valore, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($valore), 'https://') || str_contains($valore, '#')) {
                    throw new RuntimeException("Discovery OpenID Connect: «{$campo}» manca o non è un indirizzo https.");
                }
                $indirizzi[$campo] = $valore;
            }
            $metodi = $dati['token_endpoint_auth_methods_supported'] ?? null;

            // Se manca, il valore predefinito dello standard è «basic»
            return $indirizzi + ['metodi' => is_array($metodi) ? array_values(array_filter($metodi, is_string(...))) : ['client_secret_basic']];
        });
    }

    /** @return array<string, mixed> */
    private function verifica(string $token, string $issuer, string $clientId, string $jwks): array
    {
        $testata = json_decode(JWT::urlsafeB64Decode(Str::before($token, '.')), true);
        $alg = is_array($testata) ? ($testata['alg'] ?? null) : null;
        if (! is_string($alg) || ! in_array($alg, array_merge(...array_values(self::ALGORITMI)), true)) {
            throw new RuntimeException('Il provider OpenID Connect non firma l\'ID token con una chiave asimmetrica supportata.');
        }
        $kid = $testata['kid'] ?? null;
        $kid = is_string($kid) || is_int($kid) ? (string) $kid : null;

        $chiavi = $this->chiavi($jwks, $alg);
        // Chiave nuova: il provider le ha appena cambiate. Al massimo una volta al minuto
        if ($kid !== null && ! isset($chiavi[$kid]) && Cache::add('oidc:riscarica:'.hash('sha256', $jwks), true, 60)) {
            Cache::forget($this->cacheChiavi($jwks));
            $chiavi = $this->chiavi($jwks, $alg);
        }
        $chiave = $kid !== null ? ($chiavi[$kid] ?? null) : (count($chiavi) === 1 ? reset($chiavi) : null);
        if ($chiave === null) {
            throw new RuntimeException('Nessuna chiave del provider OpenID Connect corrisponde alla firma dell\'ID token.');
        }

        // Sui server condivisi l'orologio può essere indietro di qualche secondo
        JWT::$leeway = max(JWT::$leeway, 60);
        /** @var array<string, mixed> $dati */
        $dati = (array) JWT::decode($token, JWK::parseKey($chiave) ?? throw new RuntimeException('Chiave OpenID Connect non valida.'));

        $destinatari = $dati['aud'] ?? null;
        $destinatari = is_array($destinatari) ? $destinatari : [$destinatari];
        $azp = $dati['azp'] ?? null;
        $validi = is_string($dati['iss'] ?? null) && hash_equals($issuer, $dati['iss'])
            && in_array($clientId, $destinatari, true)
            && ((count($destinatari) === 1 && $azp === null) || $azp === $clientId)
            && is_numeric($dati['exp'] ?? null) && is_numeric($dati['iat'] ?? null);
        if (! $validi) {
            throw new RuntimeException('L\'ID token non è stato emesso per questo gestionale.');
        }

        return $dati;
    }

    /**
     * Le chiavi di firma adatte all'algoritmo, per `kid`. Si scartano prima
     * quelle simmetriche, private, di cifratura o di tipi non supportati, che
     * farebbero fallire la lettura di tutte le altre.
     *
     * @return array<string, array<string, mixed>>
     */
    private function chiavi(string $jwks, string $alg): array
    {
        $elenco = Cache::remember($this->cacheChiavi($jwks), now()->addMinutes(self::MINUTI_CACHE), function () use ($jwks): array {
            $chiavi = $this->json($this->richiesta($jwks)->get($jwks), 'chiavi')['keys'] ?? null;

            return is_array($chiavi) ? $chiavi : [];
        });

        $adatte = [];
        foreach ($elenco as $indice => $chiave) {
            if (! is_array($chiave) || isset($chiave['d']) || ($chiave['use'] ?? 'sig') !== 'sig'
                || ! in_array('verify', (array) ($chiave['key_ops'] ?? ['verify']), true)) {
                continue;
            }
            $tipo = match ($chiave['kty'] ?? null) {
                'RSA' => 'RSA',
                'EC', 'OKP' => $chiave['crv'] ?? null,
                default => null,
            };
            // «alg» è facoltativo: senza, vale quello del token se è del tipo della chiave
            if (is_string($tipo) && in_array($alg, self::ALGORITMI[$tipo] ?? [], true) && ($chiave['alg'] ?? $alg) === $alg) {
                $adatte[(string) ($chiave['kid'] ?? $indice)] = ['alg' => $alg] + $chiave;
            }
        }

        return $adatte;
    }

    private function cacheChiavi(string $jwks): string
    {
        return 'oidc:chiavi:'.hash('sha256', $jwks);
    }

    private function richiesta(string $url): PendingRequest
    {
        $opzioni = self::opzioni($url);
        if ($opzioni === null) {
            throw new RuntimeException('Il provider OpenID Connect ha un indirizzo non raggiungibile o non ammesso: '.parse_url($url, PHP_URL_HOST).'.');
        }

        return Http::acceptJson()->withOptions($opzioni)->withoutRedirecting()->connectTimeout(5)->timeout(10);
    }

    /** @return array<string, mixed>|null opzioni della connessione, null se l'indirizzo non è ammesso */
    private static function opzioni(string $url): ?array
    {
        return self::internoAmmesso($url) ? [] : WebhookInUscita::connessione($url);
    }

    /** Host interni scritti nel .env da chi gestisce il server: `host` (porta 443) o `host:porta`. */
    private static function internoAmmesso(string $url): bool
    {
        $parti = parse_url(Str::lower($url));
        if (! is_array($parti) || ($parti['scheme'] ?? '') !== 'https' || isset($parti['user']) || ! isset($parti['host'])) {
            return false;
        }
        $cercato = $parti['host'].':'.($parti['port'] ?? 443);
        foreach (explode(',', Str::lower((string) config('services.oidc.host_privati'))) as $voce) {
            $voce = trim($voce);
            if ($voce !== '' && $cercato === (preg_match('/:\d+$/', $voce) === 1 ? $voce : $voce.':443')) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function json(Response $risposta, string $passo): array
    {
        $dati = $risposta->successful() ? $risposta->json() : null;
        if (! is_array($dati)) {
            $errore = $risposta->json('error');

            throw new RuntimeException("Il provider OpenID Connect ha risposto {$risposta->status()} ({$passo})".(is_string($errore) ? ': '.Str::limit($errore, 60) : '').'.');
        }

        return $dati;
    }
}
