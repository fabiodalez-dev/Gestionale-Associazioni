<?php

namespace App\Services\Accesso;

use App\Services\ApiV1\WebhookInUscita;
use App\Support\HostInterni;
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

    /**
     * Chi è entrato nel provider da più secondi deve rifare l'accesso. Non zero:
     * Authentik, con «max_age=0», lo chiede solo la prima volta in ogni sessione.
     */
    private const SECONDI_ACCESSO_RECENTE = 30;

    private const EVENTO_USCITA = 'http://schemas.openid.net/event/backchannel-logout';

    /** Un avviso di uscita più vecchio non vale più. */
    private const SECONDI_AVVISO = 300;

    /** Algoritmi accettati per tipo di chiave: solo firme asimmetriche, mai HS* o «none». */
    private const ALGORITMI = [
        'RSA' => ['RS256', 'RS384', 'RS512', 'PS256'],
        'P-256' => ['ES256'],
        'P-384' => ['ES384'],
        'Ed25519' => ['EdDSA'],
    ];

    /** Pagina del provider a cui mandare la persona. */
    public function indirizzo(string $issuer, string $clientId, string $ritorno, string $stato, string $nonce, string $verifica, string $scope = 'openid email', bool $diNuovo = false): string
    {
        $pagina = $this->scoperta($issuer)['authorization_endpoint'];

        return $pagina.(str_contains($pagina, '?') ? '&' : '?').http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $ritorno,
            'scope' => $scope,
            'state' => $stato,
            'nonce' => $nonce,
            'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $verifica, true)),
            'code_challenge_method' => 'S256',
        ] + ($diNuovo ? ['prompt' => 'login', 'max_age' => self::SECONDI_ACCESSO_RECENTE] : []), '', '&', PHP_QUERY_RFC3986);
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
     * Verifica l'avviso di uscita mandato dal provider (OpenID Connect
     * Back-Channel Logout 1.0 §2.6).
     *
     * @return array{iss: string, jti: string, sub: ?string, sid: ?string}
     */
    public function uscita(string $token, string $issuer, string $clientId): array
    {
        // Chiunque può scrivere a questo indirizzo: per un testo qualsiasi non si chiama il provider
        if (preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/D', $token) !== 1) {
            throw new RuntimeException('Avviso di uscita del provider OpenID Connect rifiutato: non è un token firmato.');
        }
        $dati = $this->firmato($token, $issuer, $this->scoperta($issuer)['jwks_uri']);
        $testo = fn (string $campo): ?string => is_string($dati[$campo] ?? null) && $dati[$campo] !== '' && strlen($dati[$campo]) <= 255 ? $dati[$campo] : null;
        $eventi = is_object($dati['events'] ?? null) ? (array) $dati['events'] : [];
        $evento = $eventi[self::EVENTO_USCITA] ?? null;
        [$jti, $sub, $sid] = [$testo('jti'), $testo('sub'), $testo('sid')];

        $motivo = match (true) {
            ! in_array($clientId, is_array($dati['aud'] ?? null) ? $dati['aud'] : [$dati['aud'] ?? null], true) => 'non è per questo gestionale',
            // Con il «nonce» sarebbe un ID token, che passa dal browser
            array_key_exists('nonce', $dati) => 'contiene «nonce»',
            ! is_object($evento) && ! is_array($evento) => 'non è un avviso di uscita',
            $dati['iat'] < time() - self::SECONDI_AVVISO - JWT::$leeway => 'è troppo vecchio',
            $jti === null => 'non ha un «jti» valido',
            // Un valore illeggibile non diventa «chiudi tutto»
            (isset($dati['sub']) && $sub === null) || (isset($dati['sid']) && $sid === null) || ($sub === null && $sid === null) => 'non dice chi è uscito',
            default => null,
        };
        if ($motivo !== null) {
            throw new RuntimeException('Avviso di uscita del provider OpenID Connect rifiutato: '.$motivo.'.');
        }

        return ['iss' => $issuer, 'jti' => $jti, 'sub' => $sub, 'sid' => $sid];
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
        $dati = $this->firmato($token, $issuer, $jwks);
        $destinatari = $dati['aud'] ?? null;
        $destinatari = is_array($destinatari) ? $destinatari : [$destinatari];
        $azp = $dati['azp'] ?? null;
        if (! in_array($clientId, $destinatari, true) || ! ((count($destinatari) === 1 && $azp === null) || $azp === $clientId)) {
            throw new RuntimeException('L\'ID token non è stato emesso per questo gestionale.');
        }

        return $dati;
    }

    /**
     * Le dichiarazioni di un token firmato dal provider e non scaduto.
     *
     * @return array<string, mixed>
     */
    private function firmato(string $token, string $issuer, string $jwks): array
    {
        $testata = json_decode(JWT::urlsafeB64Decode(Str::before($token, '.')), true);
        $alg = is_array($testata) ? ($testata['alg'] ?? null) : null;
        if (! is_string($alg) || ! in_array($alg, array_merge(...array_values(self::ALGORITMI)), true)) {
            throw new RuntimeException('Il provider OpenID Connect non firma i token con una chiave asimmetrica supportata.');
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
            throw new RuntimeException('Nessuna chiave del provider OpenID Connect corrisponde alla firma del token.');
        }

        // Sui server condivisi l'orologio può essere indietro di qualche secondo
        JWT::$leeway = max(JWT::$leeway, 60);
        /** @var array<string, mixed> $dati */
        $dati = (array) JWT::decode($token, JWK::parseKey($chiave) ?? throw new RuntimeException('Chiave OpenID Connect non valida.'));

        if (! is_string($dati['iss'] ?? null) || ! hash_equals($issuer, $dati['iss']) || ! is_numeric($dati['exp'] ?? null) || ! is_numeric($dati['iat'] ?? null)) {
            throw new RuntimeException('Il token non viene dal provider OpenID Connect configurato.');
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

    /** @return array<string, mixed>|null opzioni della connessione (mai attraverso il proxy del server), null se l'indirizzo non è ammesso */
    private static function opzioni(string $url): ?array
    {
        return HostInterni::ammesso($url, config('services.oidc.host_privati')) ? ['proxy' => ''] : WebhookInUscita::connessione($url);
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
