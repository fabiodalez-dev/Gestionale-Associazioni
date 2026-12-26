<?php

namespace Tests\Feature\Plugin;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Plugin\Agganci;
use App\Plugin\SociScelti;
use App\Services\Plugin\PluginNonValido;
use App\Services\Plugin\ProvaPlugin;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;

/** I punti a cui un plugin si aggancia e i suoi file statici (#206). */
class AgganciTest extends TestCase
{
    use PluginDiProva;
    use RefreshDatabase;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
        (new RolesSeeder)->run();
        $this->admin = Utente::factory()->adminAssociazione()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->admin->associazione_id]);
        Route::middleware('web')->group(function (): void {
            Route::get('/prova-pagina', fn () => 'ok')->name('prova.pagina');
            Route::get('/prova-socio/{socio}', fn () => 'ok')->name('prova.socio');
            Route::post('/prova-elenco', fn () => 'ok')->name('prova.elenco');
        });
        Route::getRoutes()->refreshNameLookups();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->admin->associazione_id]);
    }

    public function test_la_voce_di_menu_compare_nel_gruppo_plugin(): void
    {
        $this->get(route('dashboard'))->assertOk()->assertDontSee('sidebar-heading">Plugin', false);

        app(Agganci::class)->voceMenu('Visite <b>', 'prova.pagina', 'soci.view', 'bi-door-open');

        $this->get(route('dashboard'))->assertOk()->assertSee('sidebar-heading">Plugin', false)
            ->assertSee('href="'.route('prova.pagina').'"><i class="bi bi-door-open"></i>Visite &lt;b&gt;', false);
    }

    public function test_il_pulsante_nella_scheda_porta_alla_pagina_di_quel_socio(): void
    {
        app(Agganci::class)->azioneSocio('Le sue visite', 'prova.socio', 'soci.view');

        $this->get(route('soci.show', $this->socio))->assertOk()->assertSee(route('prova.socio', $this->socio->id))->assertSee('Le sue visite');
    }

    public function test_il_pulsante_nell_elenco_manda_le_persone_scelte(): void
    {
        app(Agganci::class)->azioneElencoSoci('Segna visita', 'prova.elenco', 'soci.view');

        $this->get(route('soci.index'))->assertOk()->assertSee('formaction="'.route('prova.elenco').'"', false)->assertSee('Segna visita');
    }

    public function test_la_voce_nelle_impostazioni_dell_associazione(): void
    {
        app(Agganci::class)->sezioneImpostazioni('Registro visite', 'prova.pagina', 'soci.view');

        $this->get(route('configurazioni.index'))->assertOk()->assertSeeInOrder(['Altre configurazioni', route('prova.pagina'), 'Registro visite']);
    }

    public function test_senza_permesso_o_con_una_voce_sbagliata_la_pagina_si_apre_e_la_voce_non_c_e(): void
    {
        $agganci = app(Agganci::class);
        $agganci->voceMenu('Riservata', 'prova.pagina', 'plugin.prova.apri');
        $agganci->voceMenu('Senza pagina', 'prova.non-ce', 'soci.view');
        $agganci->voceMenu('Senza parametro', 'prova.socio', 'soci.view');

        $this->get(route('dashboard'))->assertOk()->assertDontSee('Riservata')->assertDontSee('Senza pagina')->assertDontSee('Senza parametro');
        $this->assertSame([], $agganci->visibili(Agganci::MENU));
    }

    public function test_la_prova_di_avvio_controlla_dove_portano_le_voci(): void
    {
        $agganci = app(Agganci::class);
        $agganci->voceMenu('Giusta', 'prova.pagina', 'x');
        $agganci->azioneSocio('Giusta', 'prova.socio', 'x');
        $agganci->azioneElencoSoci('Giusta', 'prova.elenco', 'x');
        $this->assertSame([], $agganci->errori());

        $agganci->voceMenu('Uno', 'prova.non-ce', 'x');
        $agganci->sezioneImpostazioni('Due', 'prova.elenco', 'x');
        $agganci->azioneSocio('Tre', 'prova.pagina', 'x');
        $agganci->azioneElencoSoci('Quattro', 'prova.pagina', 'x');
        $this->assertCount(4, $agganci->errori());

        config(['update.version' => trim(File::get(base_path('VERSION')))]);
        $nome = $this->plugin(file: ['src/PluginProvider.php' => $this->provider('app(\App\Plugin\Agganci::class)->voceMenu("Vuota", "plugin.{nome}.non-ce", "soci.view");')]);
        $this->expectException(PluginNonValido::class);
        $this->expectExceptionMessage('«Vuota» porta a');
        app(ProvaPlugin::class)->prova($this->manifesto($nome));
    }

    public function test_i_file_in_public_si_leggono_solo_se_il_plugin_e_acceso_e_solo_dei_tipi_ammessi(): void
    {
        $nome = $this->plugin(file: ['public/css/stile.css' => 'a{}', 'public/pagina.html' => '<script>', 'public/logo.svg' => '<svg>', 'src/chiave.css' => 'fuori']);
        symlink($this->cartellaPlugin."/plugins/{$nome}/src/chiave.css", $this->cartellaPlugin."/plugins/{$nome}/public/collegamento.css");
        $url = fn (string $p): string => "/plugin/{$nome}/risorse/{$p}";
        $this->get($url('css/stile.css'))->assertNotFound();

        $this->acceso($nome);
        $this->carica();

        $risposta = $this->get($url('css/stile.css'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('text/css', (string) $risposta->headers->get('Content-Type'));
        foreach (['pagina.html', 'logo.svg', 'non-ce.css', '../src/chiave.css', '..%2Fsrc%2Fchiave.css', 'collegamento.css', '../plugin.json', 'css'] as $no) {
            $this->get($url($no))->assertNotFound();
        }
        auth()->logout();
        $this->get($url('css/stile.css'))->assertRedirect(route('login'));
    }

    public function test_un_socio_di_un_altra_associazione_ferma_l_azione_in_blocco(): void
    {
        Route::post('/prova-scelti', fn () => SociScelti::daRichiesta(request(), 2))->middleware('web');
        $altro = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);

        $this->postJson('/prova-scelti', ['soci_ids' => [$this->socio->id]])->assertOk()->assertExactJson([$this->socio->id]);
        $this->postJson('/prova-scelti', ['soci_ids' => [$this->socio->id, $altro->id]])->assertJsonValidationErrors('soci_ids');
        $this->postJson('/prova-scelti', ['soci_ids' => []])->assertJsonValidationErrors('soci_ids');
        $this->postJson('/prova-scelti', ['soci_ids' => array_fill(0, 3, $this->socio->id)])->assertJsonValidationErrors('soci_ids');
    }
}
