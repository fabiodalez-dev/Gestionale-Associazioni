<?php

namespace Tests\Feature;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Sistema\ComuniItalianiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Issue #60: endpoint dei comuni per CAP e per nome nel gestionale, nell'area
 * soci e nel sito pubblico del tenant.
 */
class IndirizziEndpointTest extends TestCase
{
    use RefreshDatabase;

    private string $percorso;

    protected function setUp(): void
    {
        parent::setUp();

        $this->percorso = tempnam(sys_get_temp_dir(), 'comuni').'.json';
        file_put_contents($this->percorso, json_encode([
            ['nome' => 'Castel di Casio', 'sigla' => 'BO', 'codice_catastale' => 'C075', 'cap' => ['40030']],
            ['nome' => 'Camugnano', 'sigla' => 'BO', 'codice_catastale' => 'B572', 'cap' => ['40032', '40030']],
            ['nome' => 'Forlì', 'sigla' => 'FC', 'codice_catastale' => 'D704', 'cap' => ['47121', '47122']],
        ], JSON_UNESCAPED_UNICODE));
        $this->app->instance(ComuniItalianiService::class, new ComuniItalianiService($this->percorso));
    }

    protected function tearDown(): void
    {
        @unlink($this->percorso);
        parent::tearDown();
    }

    public function test_gestionale_richiede_il_login(): void
    {
        $this->getJson('/indirizzi/cap/40030')->assertRedirect();
        $this->get('/indirizzi/comuni?q=forli')->assertRedirect();
    }

    public function test_gestionale_cap_e_ricerca(): void
    {
        $associazione = Associazione::factory()->create();
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);

        $this->actingAs($utente)->getJson(route('indirizzi.cap', '40030'))
            ->assertOk()
            ->assertJsonPath('comuni.0.nome', 'Castel di Casio')
            ->assertJsonPath('comuni.0.cap_unico', true)
            ->assertJsonPath('comuni.1.cap_unico', false);

        $this->actingAs($utente)->getJson(route('indirizzi.comuni', ['q' => 'forli']))
            ->assertOk()
            ->assertJsonPath('comuni.0.nome', 'Forlì')
            ->assertJsonPath('comuni.0.sigla', 'FC')
            ->assertJsonPath('comuni.0.cap', ['47121', '47122']);

        $this->actingAs($utente)->getJson(route('indirizzi.cap', '123'))->assertOk()->assertExactJson(['comuni' => []]);
    }

    public function test_area_soci_per_il_socio_autenticato(): void
    {
        $this->getJson(route('area-soci.indirizzi.cap', '40030'))->assertRedirect();

        $socio = Socio::factory()->conAccessoAreaSoci()->create();

        $this->actingAs($socio, 'socio')->getJson(route('area-soci.indirizzi.cap', '40030'))
            ->assertOk()
            ->assertJsonCount(2, 'comuni');
    }

    public function test_sito_pubblico_del_tenant(): void
    {
        $attiva = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $spenta = Associazione::factory()->create(['frontend_pubblico_attivo' => false]);

        $this->getJson(route('pubblico.indirizzi.comuni', ['associazione' => $attiva->slug, 'q' => 'camu']))
            ->assertOk()
            ->assertJsonPath('comuni.0.nome', 'Camugnano');

        $this->getJson(route('pubblico.indirizzi.cap', ['associazione' => $attiva->slug, 'cap' => '47121']))
            ->assertOk()
            ->assertJsonPath('comuni.0.nome', 'Forlì');

        $this->getJson(route('pubblico.indirizzi.cap', ['associazione' => $spenta->slug, 'cap' => '47121']))->assertNotFound();

        // Registrazione di una nuova associazione: solo la ricerca per nome
        $this->getJson(route('indirizzi.pubblici.comuni', ['q' => 'forl']))->assertOk()->assertJsonPath('comuni.0.sigla', 'FC');
    }

    public function test_throttle_sul_sito_pubblico(): void
    {
        RateLimiter::clear('');
        $associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $url = route('pubblico.indirizzi.cap', ['associazione' => $associazione->slug, 'cap' => '40030']);

        for ($i = 0; $i < 30; $i++) {
            $this->getJson($url)->assertOk();
        }

        $this->getJson($url)->assertStatus(429);
    }
}
