<?php

namespace Tests\Feature\Operations;

use App\Health\RiscrittureCheck;
use App\Models\Utente;
use App\Services\Installer\InstallerService;
use App\Support\Sistema\SondaRiscritture;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Enums\Status;
use Tests\TestCase;

/**
 * Sonda della riscrittura degli URL (.htaccess): nessuna richiesta vera,
 * solo risposte finte. Il caso importante è il terzo gruppo: un server che
 * non riesce a chiamarsi non deve mai far scattare un allarme.
 */
class RiscrittureCheckTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://associazione.example';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function sonda(string $base = self::BASE): array
    {
        return app(SondaRiscritture::class)->verifica($base);
    }

    public function test_riscrittura_funzionante(): void
    {
        Http::fake([
            self::BASE.'/up' => Http::response('ok', 200),
            self::BASE.'/login/' => Http::response('', 200),
        ]);

        $esito = $this->sonda(self::BASE.'/');

        $this->assertSame(SondaRiscritture::OK, $esito['esito']);
        $this->assertSame(self::BASE.'/up', $esito['prove'][0]['url']);
        $this->assertSame(200, $esito['prove'][0]['stato']);
    }

    public function test_up_in_errore_ma_front_controller_raggiungibile_e_riscrittura_rotta(): void
    {
        Http::fake([
            self::BASE.'/up' => Http::response('errore', 500),
            self::BASE.'/public/index.php/up' => Http::response('ok', 200),
            self::BASE.'/robots.txt' => Http::response('', 404),
        ]);

        $esito = $this->sonda(self::BASE.'/index.php');

        $this->assertSame(SondaRiscritture::ROTTA, $esito['esito']);
        $this->assertStringContainsString('cartella principale', $esito['messaggio']);
        $this->assertStringContainsString('public/.htaccess', $esito['messaggio']);
        $this->assertSame([500, 200, 404], array_column($esito['prove'], 'stato'));
    }

    public function test_robots_raggiungibile_indica_solo_public_htaccess(): void
    {
        Http::fake([
            self::BASE.'/up' => Http::response('', 404),
            self::BASE.'/public/index.php/up' => Http::response('ok', 200),
            self::BASE.'/robots.txt' => Http::response('User-agent: *', 200),
        ]);

        $esito = $this->sonda();

        $this->assertSame(SondaRiscritture::ROTTA, $esito['esito']);
        $this->assertStringContainsString('cartella principale funziona, public/.htaccess no', $esito['messaggio']);
    }

    public function test_redirect_verso_public_e_riscrittura_rotta(): void
    {
        Http::fake([
            self::BASE.'/up' => Http::response('ok', 200),
            self::BASE.'/login/' => Http::response('', 301, ['Location' => self::BASE.'/public/login']),
        ]);

        $esito = $this->sonda();

        $this->assertSame(SondaRiscritture::ROTTA, $esito['esito']);
        $this->assertSame(self::BASE.'/public/login', $esito['prove'][1]['location']);
        // Nessun redirect seguito
        Http::assertSentCount(2);
    }

    public function test_redirect_relativo_verso_public_e_riscrittura_rotta(): void
    {
        $base = 'https://host.example/gestionale';
        Http::fake([
            $base.'/up' => Http::response('ok', 200),
            $base.'/login/' => Http::response('', 301, ['Location' => '/gestionale/public/login']),
        ]);

        $this->assertSame(SondaRiscritture::ROTTA, $this->sonda($base)['esito']);
    }

    public function test_app_in_un_percorso_che_contiene_public_non_e_un_allarme(): void
    {
        $base = 'https://host.example/public/gestionale';
        Http::fake([
            $base.'/up' => Http::response('ok', 200),
            $base.'/login/' => Http::response('', 301, ['Location' => $base.'/login']),
        ]);
        $this->assertSame(SondaRiscritture::OK, $this->sonda($base)['esito']);
    }

    public function test_app_in_un_percorso_che_contiene_public_con_location_relativo_non_e_un_allarme(): void
    {
        $base = 'https://host.example/public/gestionale';
        Http::fake([
            $base.'/up' => Http::response('ok', 200),
            $base.'/login/' => Http::response('', 301, ['Location' => '/public/gestionale/login']),
        ]);

        $esito = $this->sonda($base);
        $this->assertSame('/public/gestionale/login', $esito['prove'][1]['location']);
        $this->assertSame(SondaRiscritture::OK, $esito['esito']);
    }

    public function test_redirect_normale_di_login_non_e_un_allarme(): void
    {
        Http::fake([
            self::BASE.'/up' => Http::response('ok', 200),
            self::BASE.'/login/' => Http::response('', 301, ['Location' => self::BASE.'/login']),
        ]);

        $this->assertSame(SondaRiscritture::OK, $this->sonda()['esito']);
    }

    public function test_server_irraggiungibile_non_e_verificabile(): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $esito = $this->sonda();

        $this->assertSame(SondaRiscritture::NON_VERIFICABILE, $esito['esito']);
        $this->assertSame([null, null], array_column($esito['prove'], 'stato'));
    }

    public function test_nessuna_risposta_utile_non_e_verificabile(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $this->assertSame(SondaRiscritture::NON_VERIFICABILE, $this->sonda()['esito']);
    }

    public function test_base_servita_da_public_conta_come_ok_senza_richieste(): void
    {
        Http::fake();

        $this->assertSame(SondaRiscritture::OK, $this->sonda('https://host.example/gestionale/public')['esito']);
        $this->assertSame(SondaRiscritture::OK, $this->sonda('https://host.example/gestionale/public/')['esito']);
        Http::assertNothingSent();
    }

    public function test_health_check_non_verificabile_non_e_un_allarme(): void
    {
        config(['app.url' => self::BASE]);

        Http::fake(['*' => Http::failedConnection()]);
        $risultato = RiscrittureCheck::new()->run();
        $this->assertTrue($risultato->status->equals(Status::ok()));
        $this->assertSame('non verificabile', $risultato->getShortSummary());
    }

    public function test_health_check_con_riscrittura_rotta_fallisce_con_le_prove_nei_meta(): void
    {
        config(['app.url' => self::BASE]);
        Http::fake([
            self::BASE.'/up' => Http::response('', 500),
            self::BASE.'/public/index.php/up' => Http::response('ok', 200),
            self::BASE.'/robots.txt' => Http::response('', 404),
        ]);
        $risultato = RiscrittureCheck::new()->run();
        $this->assertTrue($risultato->status->equals(Status::failed()));
        $this->assertSame([self::BASE.'/up', self::BASE.'/public/index.php/up', self::BASE.'/robots.txt'], array_column($risultato->meta['prove'], 'url'));
        $this->assertSame([500, 200, 404], array_column($risultato->meta['prove'], 'stato'));
    }

    public function test_health_check_con_riscrittura_funzionante(): void
    {
        config(['app.url' => self::BASE]);
        Http::fake(fn (Request $r) => Http::response('', 200));

        $this->assertTrue(RiscrittureCheck::new()->run()->status->equals(Status::ok()));
    }

    public function test_pagina_di_benvenuto_avvisa_solo_con_la_riscrittura_rotta(): void
    {
        $lock = sys_get_temp_dir().'/installer_test_'.uniqid().'.lock';
        $inCorso = sys_get_temp_dir().'/installer_test_'.uniqid().'.in-corso';
        config(['installer.enforce_in_tests' => true, 'installer.lock_file' => $lock, 'installer.in_progress_file' => $inCorso]);
        // Con il .env mancante l'installer lo crea e ripete la richiesta: in una
        // copia nuova del progetto il primo giro finirebbe su /install/admin
        $env = sys_get_temp_dir().'/installer_test_'.uniqid().'.env';
        File::copy(base_path('.env.example'), $env);
        config(['installer.env_file' => $env]);
        $this->beforeApplicationDestroyed(fn () => File::delete([$lock, $inCorso, $env]));
        $this->seed(RolesSeeder::class);
        $this->partialMock(InstallerService::class, fn ($mock) => $mock->shouldReceive('collegaStorage')->andReturnTrue());

        $this->post('/install/admin', [
            'associazione_nome' => 'APS Demo', 'associazione_email' => 'info@apsdemo.it',
            'nome' => 'Mario', 'cognome' => 'Rossi', 'email' => 'mario@apsdemo.it',
            'password' => 'SuperSegreta123', 'password_confirmation' => 'SuperSegreta123',
        ])->assertRedirect(route('benvenuto'));

        // Riscrittura rotta (APP_URL dei test: http://localhost)
        config(['app.url' => 'http://localhost']);
        Http::fake([
            'http://localhost/up' => Http::response('', 500),
            'http://localhost/public/index.php/up' => Http::response('ok', 200),
            'http://localhost/robots.txt' => Http::response('', 404),
        ]);
        $this->get('/benvenuto')->assertOk()->assertSee('avviso-riscritture', false)->assertSee('public/.htaccess');
    }

    public function test_pagina_di_benvenuto_sonda_app_url_e_non_l_host_della_richiesta(): void
    {
        $this->seed(RolesSeeder::class);
        config(['app.url' => self::BASE]);
        Http::fake(['*' => Http::response('', 200)]);

        $this->actingAs(Utente::factory()->superAdmin()->create())
            ->get('http://altro-host.example/benvenuto')->assertOk();

        Http::assertSent(fn (Request $r) => $r->url() === self::BASE.'/up');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'altro-host.example'));
    }

    public function test_pagina_di_benvenuto_senza_avviso_se_non_verificabile(): void
    {
        $this->seed(RolesSeeder::class);
        Http::fake(['*' => Http::failedConnection()]);

        $this->actingAs(Utente::factory()->superAdmin()->create())
            ->get('/benvenuto')->assertOk()->assertDontSee('avviso-riscritture', false);
    }

    public function test_pagina_di_benvenuto_senza_avviso_se_la_riscrittura_funziona(): void
    {
        $this->seed(RolesSeeder::class);
        Http::fake(['*' => Http::response('', 200)]);

        $this->actingAs(Utente::factory()->superAdmin()->create())
            ->get('/benvenuto')->assertOk()->assertDontSee('avviso-riscritture', false);
    }
}
