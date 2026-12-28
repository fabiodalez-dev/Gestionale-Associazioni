<?php

namespace Tests\Feature\Auth;

use App\Services\Accesso\ClienteOidc;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/** Dialogo con il provider OpenID Connect (#304): discovery, scambio del codice e ID token. */
class ClienteOidcTest extends TestCase
{
    use ProviderOidcFinto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accendiOidc();
    }

    /** @return array<string, mixed> */
    private function leggi(?string $segreto = 'segreto'): array
    {
        return app(ClienteOidc::class)->dichiarazioni(self::ISSUER, self::CLIENT, $segreto, 'https://g.it/ritorno', 'codice-buono', 'verifica-1');
    }

    private function dimenticaScoperta(): void
    {
        Cache::forget('oidc:scoperta:'.hash('sha256', self::ISSUER));
    }

    private function assertRifiuta(string $caso): void
    {
        try {
            $this->leggi();
        } catch (Throwable) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Accettato: '.$caso);
    }

    private function chieste(string $fine): int
    {
        return Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), $fine))->count();
    }

    public function test_indirizzo_con_pkce_stato_e_nonce(): void
    {
        $this->scoperta = ['authorization_endpoint' => 'https://sso.faro.it/authorize?p=staff'];
        $indirizzo = app(ClienteOidc::class)->indirizzo(self::ISSUER, self::CLIENT, 'https://g.it/ritorno', 'stato-1', 'n-1', 'verifica-1');

        $this->assertStringStartsWith('https://sso.faro.it/authorize?p=staff&', $indirizzo);
        parse_str((string) parse_url($indirizzo, PHP_URL_QUERY), $query);
        $this->assertSame(['code', self::CLIENT, 'https://g.it/ritorno', 'openid email', 'stato-1', 'n-1', 'S256', JWT::urlsafeB64Encode(hash('sha256', 'verifica-1', true))], [
            $query['response_type'], $query['client_id'], $query['redirect_uri'], $query['scope'], $query['state'], $query['nonce'], $query['code_challenge_method'], $query['code_challenge'],
        ]);
        $this->assertStringNotContainsString('segreto', $indirizzo);
        $this->assertStringNotContainsString('verifica-1', $indirizzo);
        // La barra finale dell'issuer non si raddoppia nella discovery, che poi resta in cache
        app(ClienteOidc::class)->indirizzo(self::ISSUER, self::CLIENT, 'https://g.it/ritorno', 's', 'n', 'v');
        $this->assertSame(1, $this->chieste('/application/o/staff/.well-known/openid-configuration'));
    }

    public function test_client_secret_basic_poi_post_e_client_pubblico(): void
    {
        $richiesta = fn (): Request => Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/token'))->last()[0];

        $this->assertSame(self::SUB, $this->leggi('se:gr&eto')['sub']);
        $this->assertSame('Basic '.base64_encode(self::CLIENT.':se%3Agr%26eto'), $richiesta()->header('Authorization')[0]);
        $this->assertSame(['authorization_code', 'codice-buono', 'https://g.it/ritorno', 'verifica-1'], [$richiesta()['grant_type'], $richiesta()['code'], $richiesta()['redirect_uri'], $richiesta()['code_verifier']]);
        $this->assertArrayNotHasKey('client_secret', $richiesta()->data());

        $this->leggi(null);
        $this->assertFalse($richiesta()->hasHeader('Authorization'));
        $this->assertSame(self::CLIENT, $richiesta()['client_id']);
        $this->assertArrayNotHasKey('client_secret', $richiesta()->data());

        // «post» solo se il provider non accetta «basic»
        $this->dimenticaScoperta();
        $this->scoperta = ['token_endpoint_auth_methods_supported' => ['client_secret_post']];
        $this->leggi();
        $this->assertFalse($richiesta()->hasHeader('Authorization'));
        $this->assertSame('segreto', $richiesta()['client_secret']);
    }

    public function test_discovery_sbagliata_rifiutata(): void
    {
        $casi = [
            'issuer senza barra' => ['issuer' => rtrim(self::ISSUER, '/')],
            'pagina di accesso in http' => ['authorization_endpoint' => 'http://sso.faro.it/authorize'],
            'chiavi mancanti' => ['jwks_uri' => null],
            'token verso la rete interna' => ['token_endpoint' => 'https://10.0.0.5/token'],
            'chiavi verso un host interno' => ['jwks_uri' => 'https://vault.lan/jwks'],
            'token verso i metadati del cloud' => ['token_endpoint' => 'https://169.254.169.254/token'],
        ];
        foreach ($casi as $caso => $scoperta) {
            $this->dimenticaScoperta();
            $this->scoperta = $scoperta;
            $this->assertRifiuta($caso);
        }
        Http::assertNotSent(fn (Request $r): bool => ! str_starts_with($r->url(), 'https://sso.faro.it/'));
    }

    public function test_host_interni_solo_dal_file_env_e_con_la_porta_giusta(): void
    {
        $this->assertTrue(ClienteOidc::raggiungibile('https://sso.faro.it/x'));
        foreach (['http://sso.faro.it', 'https://sso.lan', 'https://10.1.2.3', 'https://127.0.0.1', 'https://utente:pw@sso.faro.it'] as $url) {
            $this->assertFalse(ClienteOidc::raggiungibile($url), $url);
        }

        config(['services.oidc.host_privati' => ' SSO.lan , 10.1.2.3:8443']);
        foreach (['https://sso.lan/realms/x' => true, 'https://sso.lan:443' => true, 'https://sso.lan:9000' => false, 'http://sso.lan' => false, 'https://10.1.2.3:8443/a' => true, 'https://10.1.2.3' => false, 'https://altro.sso.lan' => false, 'https://a@sso.lan' => false] as $url => $ammesso) {
            $this->assertSame($ammesso, ClienteOidc::raggiungibile($url), $url);
        }
        config(['services.oidc.host_privati' => '']);
        $this->assertFalse(ClienteOidc::raggiungibile('https://10.1.2.3:8443'));
    }

    public function test_token_falsi_scaduti_o_per_altri_rifiutati(): void
    {
        $casi = [
            'firma di un altro' => fn (): string => $this->firma(chiave: 'k2', kid: 'k1'),
            'altro emittente' => fn (): string => $this->firma(['iss' => rtrim(self::ISSUER, '/')]),
            'altro destinatario' => fn (): string => $this->firma(['aud' => 'altra-app']),
            'più destinatari senza azp' => fn (): string => $this->firma(['aud' => [self::CLIENT, 'altra-app']]),
            'azp di un altro' => fn (): string => $this->firma(['azp' => 'altra-app']),
            'scaduto' => fn (): string => $this->firma(['exp' => time() - 120]),
            'senza scadenza' => fn (): string => $this->firma(['exp' => null]),
            'HS256 con la chiave pubblica come segreto' => fn (): string => JWT::encode(['iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => self::SUB, 'iat' => time(), 'exp' => time() + 300], self::pubblica()['n'], 'HS256', 'k1'),
            'senza firma' => fn (): string => JWT::urlsafeB64Encode('{"alg":"none"}').'.'.explode('.', $this->firma())[1].'.',
            'non un token' => fn (): string => 'x',
        ];
        foreach ($casi as $caso => $token) {
            $this->token = $token();
            $this->assertRifiuta($caso);
        }

        $this->token = $this->firma(['aud' => [self::CLIENT, 'altra-app'], 'azp' => self::CLIENT, 'exp' => time() - 30]);
        $this->assertSame(self::SUB, $this->leggi()['sub']);
    }

    public function test_chiavi_non_adatte_scartate_e_alg_mancante(): void
    {
        // Così com'è, un elenco del genere farebbe fallire la libreria
        $senzaAlg = self::pubblica();
        unset($senzaAlg['alg'], $senzaAlg['use']);
        $this->pubblicate = [
            ['kty' => 'oct', 'kid' => 'k0', 'k' => 'c2VncmV0bw', 'alg' => 'HS256'],
            ['kty' => 'OKP', 'crv' => 'X25519', 'kid' => 'x', 'x' => 'AAAA'],
            ['use' => 'enc'] + self::pubblica('k2'),
            $senzaAlg,
            self::pubblica('ec'),
        ];
        $this->assertSame(self::SUB, $this->leggi()['sub']);

        $this->token = $this->firma(chiave: 'ec', alg: 'ES256');
        $this->assertSame(self::SUB, $this->leggi()['sub']);

        $this->token = $this->firma(chiave: 'k2');
        $this->assertRifiuta('chiave di cifratura');
    }

    public function test_chiavi_cambiate_riscaricate_al_massimo_una_volta_al_minuto(): void
    {
        $this->leggi();
        $this->leggi();
        $this->assertSame(1, $this->chieste('/jwks'));

        $this->pubblicate = [self::pubblica('k2')];
        $this->token = $this->firma(chiave: 'k2');
        $this->assertSame(self::SUB, $this->leggi()['sub']);
        $this->assertSame(2, $this->chieste('/jwks'));

        $this->token = $this->firma(kid: 'inventato');
        $this->assertRifiuta('kid sconosciuto');
        $this->assertRifiuta('kid sconosciuto');
        $this->assertSame(2, $this->chieste('/jwks'));
        $this->travel(61)->seconds();
        $this->assertRifiuta('kid sconosciuto');
        $this->assertSame(3, $this->chieste('/jwks'));
    }

    public function test_un_errore_del_provider_non_resta_in_cache(): void
    {
        $this->scoperta = ['issuer' => 'https://altro.it'];
        $this->assertRifiuta('issuer di un altro');
        $this->scoperta = [];
        $this->assertSame(self::SUB, $this->leggi()['sub']);
    }

    public function test_risposta_senza_id_token_rifiutata(): void
    {
        foreach (['', 7] as $token) {
            $this->dimenticaScoperta();
            Http::swap(new Factory);
            Http::fake([
                '*/openid-configuration' => Http::response(['issuer' => self::ISSUER, 'authorization_endpoint' => 'https://sso.faro.it/authorize', 'token_endpoint' => 'https://sso.faro.it/token', 'jwks_uri' => 'https://sso.faro.it/jwks']),
                '*/token' => Http::response(['access_token' => 'a', 'id_token' => $token]),
            ]);
            try {
                $this->leggi();
                $this->fail('Accettato');
            } catch (RuntimeException $e) {
                $this->assertSame('Il provider OpenID Connect non ha restituito l\'ID token.', $e->getMessage());
            }
        }
    }

    public function test_senza_kid_si_accetta_solo_se_la_chiave_e_una_sola(): void
    {
        $senzaKid = JWT::encode(['iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => self::SUB, 'iat' => time(), 'exp' => time() + 300], self::chiave(), 'RS256');
        $this->pubblicate = [self::pubblica()];
        $this->token = $senzaKid;
        $this->assertSame(self::SUB, $this->leggi()['sub']);

        // Con due chiavi non si prova a indovinare
        Cache::flush();
        $this->pubblicate = [self::pubblica(), self::pubblica('k2')];
        $this->assertRifiuta('senza kid con due chiavi');
        // Una di un altro algoritmo non conta
        Cache::flush();
        $this->pubblicate = [self::pubblica('ec'), self::pubblica()];
        $this->assertSame(self::SUB, $this->leggi()['sub']);
    }

    public function test_chiavi_private_non_per_la_verifica_o_di_un_altro_algoritmo_non_valgono(): void
    {
        foreach (['privata' => ['d' => 'AAAA'], 'solo per cifrare' => ['key_ops' => ['encrypt']], 'altro algoritmo' => ['alg' => 'RS512'], 'tipo sconosciuto' => ['kty' => 'boh'], 'senza tipo' => ['kty' => null]] as $caso => $sopra) {
            Cache::flush();
            $this->pubblicate = [$sopra + self::pubblica()];
            $this->assertRifiuta($caso);
        }
        Cache::flush();
        $this->pubblicate = ['non una chiave', ['key_ops' => ['verify']] + self::pubblica()];
        $this->assertSame(self::SUB, $this->leggi()['sub']);
    }
}
