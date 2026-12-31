<?php

namespace Tests\Feature\Auth;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Symfony\Component\HttpFoundation\Response;

/** Un provider OpenID Connect simulato, con ID token firmati davvero. */
trait ProviderOidcFinto
{
    private const ISSUER = 'https://sso.faro.it/application/o/staff/';

    private const CLIENT = 'gestionale';

    private const SUB = 'Ab12-cd';

    /** @var array<string, OpenSSLAsymmetricKey> */
    private static array $chiaviOidc = [];

    /** @var array<string, mixed> cambia la discovery */
    private array $scoperta = [];

    /** @var array<string, mixed> cambia le dichiarazioni dell'ID token */
    private array $dichiarazioni = [];

    /** @var list<array<string, mixed>>|null chiavi pubblicate; null = quella giusta */
    private ?array $pubblicate = null;

    private ?string $token = null;

    private string $nonceOidc = 'n-1';

    /** @var array<string, string> parametri dell'ultima richiesta al provider */
    private array $richiestaOidc = [];

    protected function accendiOidc(?string $segreto = 'segreto'): void
    {
        config(['services.oidc' => ['issuer' => self::ISSUER, 'client_id' => self::CLIENT, 'client_secret' => $segreto === null ? null : Crypt::encryptString($segreto), 'nome' => 'Faro ID', 'host_privati' => null]]);
        Http::preventStrayRequests();
        Http::fake([
            'sso.faro.it/application/o/staff/.well-known/openid-configuration' => fn () => Http::response($this->scoperta + [
                'issuer' => self::ISSUER,
                'authorization_endpoint' => 'https://sso.faro.it/authorize',
                'token_endpoint' => 'https://sso.faro.it/token',
                'jwks_uri' => 'https://sso.faro.it/jwks',
            ]),
            'sso.faro.it/token' => fn (Request $r) => $r['code'] === 'codice-buono'
                ? Http::response(['access_token' => 'a', 'id_token' => $this->token ?? $this->firma()])
                : Http::response(['error' => 'invalid_grant'], 400),
            'sso.faro.it/jwks' => fn () => Http::response(['keys' => $this->pubblicate ?? [self::pubblica()]]),
        ]);
    }

    private static function chiave(string $nome = 'k1'): OpenSSLAsymmetricKey
    {
        return self::$chiaviOidc[$nome] ??= openssl_pkey_new($nome === 'ec'
            ? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']
            : ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    /**
     * La parte pubblica come la espone il provider.
     *
     * @return array<string, string>
     */
    private static function pubblica(string $nome = 'k1'): array
    {
        $dati = openssl_pkey_get_details(self::chiave($nome));

        return ['kid' => $nome, 'use' => 'sig'] + ($nome === 'ec'
            // OpenSSL toglie gli zeri iniziali, ma in una JWK le coordinate sono sempre di 32 byte
            ? ['kty' => 'EC', 'crv' => 'P-256', 'alg' => 'ES256', 'x' => JWT::urlsafeB64Encode(str_pad($dati['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => JWT::urlsafeB64Encode(str_pad($dati['ec']['y'], 32, "\0", STR_PAD_LEFT))]
            : ['kty' => 'RSA', 'alg' => 'RS256', 'n' => JWT::urlsafeB64Encode($dati['rsa']['n']), 'e' => JWT::urlsafeB64Encode($dati['rsa']['e'])]);
    }

    /**
     * L'indirizzo con cui il provider rimanda indietro, dopo la partenza dal
     * login (un reindirizzamento) o dal profilo (una pagina che prosegue).
     *
     * @param  TestResponse<Response>  $partenza
     * @param  array<string, string>  $sopra
     */
    private function ritornoOidc(TestResponse $partenza, array $sopra = []): string
    {
        $verso = preg_match('/<a href="([^"]+)" id="prosegui"/', (string) $partenza->getContent(), $trovato) === 1
            ? html_entity_decode($trovato[1])
            : (string) $partenza->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://sso.faro.it/authorize?', $verso);
        parse_str((string) parse_url($verso, PHP_URL_QUERY), $this->richiestaOidc);
        $this->assertSame(route('oidc.ritorno'), $this->richiestaOidc['redirect_uri']);
        $this->nonceOidc = $this->richiestaOidc['nonce'];

        return '/accesso/oidc/completa?'.http_build_query($sopra + ['code' => 'codice-buono', 'state' => $this->richiestaOidc['state']]);
    }

    /** @param  array<string, mixed>  $sopra */
    private function firma(array $sopra = [], string $chiave = 'k1', string $alg = 'RS256', ?string $kid = null): string
    {
        return JWT::encode(array_filter($sopra + $this->dichiarazioni + [
            'iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => self::SUB, 'nonce' => $this->nonceOidc, 'iat' => time() + 5, 'exp' => time() + 300,
        ], fn (mixed $v): bool => $v !== null), self::chiave($chiave), $alg, $kid ?? $chiave);
    }
}
