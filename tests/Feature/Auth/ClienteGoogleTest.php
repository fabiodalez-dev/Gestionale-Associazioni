<?php

namespace Tests\Feature\Auth;

use App\Services\Accesso\ClienteGoogle;
use Exception;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

/**
 * Dialogo con Google tramite Socialite (#210), con le risposte di Google
 * simulate e un ID token firmato qui: il servizio vero non si chiama mai.
 */
class ClienteGoogleTest extends TestCase
{
    private const ID = 'prova.apps.googleusercontent.com';

    /** @var array<int, array<string, mixed>> richieste uscite */
    private array $uscite = [];

    protected function setUp(): void
    {
        parent::setUp();
        request()->setLaravelSession(app('session.store'));
    }

    private function chiave(): OpenSSLAsymmetricKey
    {
        $chiave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $chiave);

        return $chiave;
    }

    /** @param  array<string, mixed>  $sopra */
    private function token(OpenSSLAsymmetricKey $chiave, array $sopra = []): string
    {
        return JWT::encode($sopra + [
            'iss' => 'https://accounts.google.com', 'aud' => self::ID, 'sub' => '1101694844', 'hd' => 'faro.it',
            'email' => 'ada@faro.it', 'email_verified' => true, 'nonce' => 'n-1', 'iat' => time() + 5, 'exp' => time() + 3600,
        ], $chiave, 'RS256', 'k1');
    }

    /** @param  array<string, mixed>  $risposta */
    private function google(array $risposta, OpenSSLAsymmetricKey $pubblicata): void
    {
        $rsa = openssl_pkey_get_details($pubblicata)['rsa'];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], (string) json_encode($risposta)),
            new Response(200, [], (string) json_encode(['keys' => [[
                'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'k1',
                'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
            ]]])),
        ]));
        $handler->push(Middleware::history($this->uscite));
        $this->app->bind(Client::class, fn (): Client => new Client(['handler' => $handler]));
    }

    public function test_indirizzo_con_stato_nonce_dominio_e_pkce(): void
    {
        $indirizzo = app(ClienteGoogle::class)->indirizzo(self::ID, 'segreto', 'stato-1', 'n-1', 'faro.it');

        $this->assertStringStartsWith('https://accounts.google.com/', $indirizzo);
        $this->assertStringNotContainsString('segreto', $indirizzo);
        parse_str((string) parse_url($indirizzo, PHP_URL_QUERY), $query);
        $this->assertSame(['stato-1', 'n-1', 'faro.it', 'S256', 'code', self::ID, route('google.ritorno')], [
            $query['state'], $query['nonce'], $query['hd'], $query['code_challenge_method'], $query['response_type'], $query['client_id'], $query['redirect_uri'],
        ]);
        $this->assertStringContainsString('openid', $query['scope']);
    }

    public function test_legge_le_dichiarazioni_dall_id_token_firmato(): void
    {
        $chiave = $this->chiave();
        $this->google(['access_token' => 'a', 'id_token' => $this->token($chiave)], $chiave);
        $cliente = app(ClienteGoogle::class);
        $cliente->indirizzo(self::ID, 'segreto', 'stato-1', 'n-1', 'faro.it');
        $verifica = session('code_verifier');

        $dati = $cliente->dichiarazioni(self::ID, 'segreto', 'codice-1');

        $this->assertSame(['1101694844', 'faro.it', 'n-1', true], [$dati['sub'], $dati['hd'], $dati['nonce'], $dati['email_verified']]);
        parse_str((string) $this->uscite[0]['request']->getBody(), $inviati);
        $this->assertSame(['codice-1', $verifica], [$inviati['code'], $inviati['code_verifier']]);
        // Token e chiavi, mai «userinfo»
        $this->assertCount(2, $this->uscite);
        $this->assertStringEndsWith('/certs', (string) $this->uscite[1]['request']->getUri());
    }

    public function test_token_falsi_scaduti_o_per_altri_rifiutati(): void
    {
        $chiave = $this->chiave();
        $casi = [
            'firma di un altro' => $this->token($this->chiave()),
            'altro destinatario' => $this->token($chiave, ['aud' => 'altra-app']),
            'altro emittente' => $this->token($chiave, ['iss' => 'https://estraneo.it']),
            'scaduto' => $this->token($chiave, ['exp' => time() - 600]),
            'assente' => null,
        ];

        foreach ($casi as $caso => $token) {
            $this->google(['access_token' => 'a', 'id_token' => $token], $chiave);
            try {
                app(ClienteGoogle::class)->dichiarazioni(self::ID, 'segreto', 'codice-1');
            } catch (Exception) {
                $this->addToAssertionCount(1);

                continue;
            }
            $this->fail('Accettato: '.$caso);
        }
    }
}
