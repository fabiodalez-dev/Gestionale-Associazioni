<?php

namespace Tests\Feature\Auth;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;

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
            ? ['kty' => 'EC', 'crv' => 'P-256', 'alg' => 'ES256', 'x' => JWT::urlsafeB64Encode($dati['ec']['x']), 'y' => JWT::urlsafeB64Encode($dati['ec']['y'])]
            : ['kty' => 'RSA', 'alg' => 'RS256', 'n' => JWT::urlsafeB64Encode($dati['rsa']['n']), 'e' => JWT::urlsafeB64Encode($dati['rsa']['e'])]);
    }

    /** @param  array<string, mixed>  $sopra */
    private function firma(array $sopra = [], string $chiave = 'k1', string $alg = 'RS256', ?string $kid = null): string
    {
        return JWT::encode(array_filter($sopra + $this->dichiarazioni + [
            'iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => self::SUB, 'nonce' => $this->nonceOidc, 'iat' => time() + 5, 'exp' => time() + 300,
        ], fn (mixed $v): bool => $v !== null), self::chiave($chiave), $alg, $kid ?? $chiave);
    }
}
