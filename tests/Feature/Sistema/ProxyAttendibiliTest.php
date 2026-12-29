<?php

namespace Tests\Feature\Sistema;

use App\Models\Utente;
use App\Support\ProxyAttendibili;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Installazioni dietro un reverse proxy (#330). */
class ProxyAttendibiliTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/prova-proxy', fn (Request $r) => ['ip' => $r->ip(), 'https' => $r->isSecure(), 'host' => $r->getHost()]);
    }

    protected function tearDown(): void
    {
        // Symfony li tiene in una proprietà statica
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    /** @return array<string, array{string, bool}> */
    public static function voci(): array
    {
        return [
            'ipv4' => ['127.0.0.1', true],
            'ipv6' => ['::1', true],
            'rete docker' => ['172.18.0.0/16', true],
            'rete privata più grande' => ['10.0.0.0/8', true],
            'rete ipv6' => ['fd00:1::/64', true],
            'jolly' => ['*', false],
            'doppio jolly' => ['**', false],
            'tutto internet' => ['0.0.0.0/0', false],
            'tutto internet ipv6' => ['::/0', false],
            'metà internet' => ['128.0.0.0/1', false],
            'indirizzo nullo' => ['0.0.0.0', false],
            'prefisso troppo lungo' => ['10.0.0.0/33', false],
            'prefisso vuoto' => ['10.0.0.0/', false],
            'prefisso non numerico' => ['10.0.0.0/8x', false],
            'nome' => ['proxy.lan', false],
            'parola di laravel' => ['REMOTE_ADDR', false],
        ];
    }

    #[DataProvider('voci')]
    public function test_si_accettano_solo_indirizzi_e_reti_precise(string $voce, bool $ammessa): void
    {
        $this->assertSame($ammessa ? ['ammessi' => [$voce], 'scartati' => []] : ['ammessi' => [], 'scartati' => [$voce]], ProxyAttendibili::leggi($voce));
    }

    public function test_l_elenco_ignora_spazi_vuoti_e_doppioni(): void
    {
        $this->assertSame(['ammessi' => ['127.0.0.1', '::1'], 'scartati' => ['*']], ProxyAttendibili::leggi(' 127.0.0.1 ,, ::1,*,127.0.0.1'));
        $this->assertSame(['ammessi' => [], 'scartati' => []], ProxyAttendibili::leggi(null));
        $this->assertSame(['ammessi' => [], 'scartati' => []], ProxyAttendibili::leggi(''));
    }

    /** @return array<string, mixed> */
    private function visita(string $da = '172.18.0.2'): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $da])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.45', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'cattivo.example'])
            ->get('http://localhost/prova-proxy')->assertOk()->json();
    }

    public function test_senza_proxy_configurati_le_intestazioni_non_contano(): void
    {
        $this->assertSame(['ip' => '172.18.0.2', 'https' => false, 'host' => 'localhost'], $this->visita());
    }

    public function test_dal_proxy_configurato_arrivano_ip_e_https_ma_non_l_host(): void
    {
        config(['trustedproxy.proxies' => ['172.18.0.0/16']]);

        $this->assertSame(['ip' => '203.0.113.45', 'https' => true, 'host' => 'localhost'], $this->visita());
    }

    public function test_chi_non_passa_dal_proxy_non_puo_falsificare_l_ip(): void
    {
        config(['trustedproxy.proxies' => ['172.18.0.0/16']]);

        $this->assertSame(['ip' => '198.51.100.7', 'https' => false, 'host' => 'localhost'], $this->visita('198.51.100.7'));
    }

    public function test_un_link_firmato_in_https_vale_anche_dietro_il_proxy(): void
    {
        Route::get('/prova-firma', fn () => 'ok')->middleware('signed')->name('prova.firma');
        app('router')->getRoutes()->refreshNameLookups();
        URL::forceRootUrl('https://localhost');
        URL::forceScheme('https');
        $link = str_replace('https://', 'http://', URL::signedRoute('prova.firma'));
        URL::forceRootUrl(null);
        URL::forceScheme(null);
        $chiedi = fn () => $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])->withHeaders(['X-Forwarded-Proto' => 'https'])->get($link);

        $chiedi()->assertForbidden();
        config(['trustedproxy.proxies' => ['172.18.0.2']]);
        $chiedi()->assertOk();
    }

    public function test_il_middleware_di_laravel_legge_questa_configurazione(): void
    {
        $this->assertArrayHasKey('proxies', config('trustedproxy'));
        $this->assertArrayHasKey('scartati', config('trustedproxy'));
        $this->assertTrue(app(Kernel::class)->hasMiddleware(TrustProxies::class));
    }

    public function test_impostazioni_di_sistema_mostra_ip_https_e_voci_scartate(): void
    {
        config(['trustedproxy.proxies' => ['172.18.0.0/16'], 'trustedproxy.scartati' => ['*', '<b>x</b>']]);
        $this->actingAs(Utente::factory()->superAdmin()->create());

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])->withHeaders(['X-Forwarded-For' => '203.0.113.45'])
            ->get(route('impostazioni-sistema.index', 'sistema'))->assertOk()
            ->assertSee('203.0.113.45')->assertSee('172.18.0.0/16')
            ->assertSee('TRUSTED_PROXIES contiene voci non valide')->assertSee('<b>x</b>')->assertDontSee('<b>x</b>', false);
    }

    public function test_avviso_se_il_sito_e_in_https_ma_la_richiesta_arriva_in_http(): void
    {
        $this->actingAs(Utente::factory()->superAdmin()->create());
        $avviso = 'al gestionale questa richiesta arriva in HTTP';
        config(['installer.enabled' => false, 'app.url' => 'https://soci.example.org']);
        $pagina = fn () => $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])->withHeaders(['X-Forwarded-Proto' => 'https'])->get('http://localhost/impostazioni-sistema/sistema')->assertOk();

        $pagina()->assertDontSee($avviso);
        $this->app['env'] = 'production';
        $pagina()->assertSee($avviso);
        config(['trustedproxy.proxies' => ['172.18.0.2']]);
        $pagina()->assertDontSee($avviso);
    }
}
