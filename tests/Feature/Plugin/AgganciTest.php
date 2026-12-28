<?php

namespace Tests\Feature\Plugin;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Socio;
use App\Models\Utente;
use App\Plugin\Agganci;
use App\Plugin\SociScelti;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Plugin\AmbitiPlugin;
use App\Services\Plugin\PluginNonValido;
use App\Services\Plugin\ProvaPlugin;
use App\Services\Plugin\StatoPlugin;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
        $this->admin = $this->amministratore();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->admin->associazione_id]);
        Route::middleware('web')->group(function (): void {
            Route::get('/prova-pagina', fn () => 'ok')->name('prova.pagina');
            Route::get('/prova-socio/{socio}', fn () => 'ok')->name('prova.socio');
            Route::get('/prova-evento/{evento}', fn () => 'ok')->name('prova.evento');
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

    public function test_il_pulsante_di_ogni_evento_porta_alla_pagina_di_quell_evento(): void
    {
        $agganci = app(Agganci::class);
        $agganci->azioneEvento('Scheda tecnica', 'prova.evento', 'eventi.view', 'bi-signpost');
        $agganci->azioneEvento('Riservata', 'prova.evento', 'plugin.prova.apri');
        $eventi = Evento::factory()->count(2)->create(['associazione_id' => $this->admin->associazione_id]);

        $pagina = $this->get(route('eventi.index'))->assertOk()->assertSee('title="Scheda tecnica"', false)->assertDontSee('Riservata');
        foreach ($eventi as $evento) {
            $pagina->assertSee('href="'.route('prova.evento', $evento->id).'"', false);
        }
    }

    public function test_in_un_elenco_permessi_e_associazioni_si_leggono_una_volta(): void
    {
        Route::get('/plugin/prova/evento/{evento}', fn () => 'ok')->name('plugin.prova.evento');
        Route::getRoutes()->refreshNameLookups();
        $agganci = app(Agganci::class);
        $agganci->azioneEvento('Scheda tecnica', 'plugin.prova.evento', 'eventi.view');
        $interrogazioni = function (int $righe) use ($agganci): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $voci = $agganci->perOgni(Agganci::EVENTO, array_map(fn (int $i): array => ['evento' => "e$i"], range(1, $righe)));
            DB::disableQueryLog();
            $this->assertCount($righe, $voci);
            $this->assertSame(route('plugin.prova.evento', 'e'.$righe), $voci[$righe - 1][0]['url']);

            return count(DB::getQueryLog());
        };
        $interrogazioni(1);
        $this->assertSame($interrogazioni(1), $interrogazioni(25));
        $this->assertSame([], $agganci->perOgni(Agganci::EVENTO, []));

        app(AmbitiPlugin::class)->limita('prova', [], []);
        $this->assertSame(['a' => []], $agganci->perOgni(Agganci::EVENTO, ['a' => ['evento' => 'e1']]));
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
        $agganci->azioneEvento('Giusta', 'prova.evento', 'x');
        $this->assertSame([], $agganci->errori());

        $agganci->voceMenu('Uno', 'prova.non-ce', 'x');
        $agganci->sezioneImpostazioni('Due', 'prova.elenco', 'x');
        $agganci->azioneSocio('Tre', 'prova.pagina', 'x');
        $agganci->azioneElencoSoci('Quattro', 'prova.pagina', 'x');
        $agganci->azioneEvento('Cinque', 'prova.socio', 'x');
        $this->assertCount(5, $agganci->errori());
        $this->assertStringContainsString('«Cinque» deve portare a una pagina GET con il solo parametro {evento}', implode(' ', $agganci->errori()));

        config(['update.version' => trim(File::get(base_path('VERSION')))]);
        $nome = $this->plugin(file: ['src/PluginProvider.php' => $this->provider('app(\App\Plugin\Agganci::class)->voceMenu("Vuota", "plugin.{nome}.non-ce", "soci.view");')]);
        $this->expectException(PluginNonValido::class);
        $this->expectExceptionMessage('«Vuota» porta a');
        app(ProvaPlugin::class)->prova($this->manifesto($nome));
    }

    public function test_la_voce_sbagliata_di_un_altro_plugin_non_boccia_quello_in_prova(): void
    {
        $versione = trim(File::get(base_path('VERSION')));
        config(['update.version' => $versione]);
        $sano = $this->plugin(['gestionale_da' => '0.1.0', 'gestionale_fino' => '99.0']);
        $rotto = $this->plugin(['gestionale_da' => '0.1.0', 'gestionale_fino' => '99.0'], [
            'src/PluginProvider.php' => $this->provider('app(\App\Plugin\Agganci::class)->voceMenu("Altrui", "plugin.{nome}.non-ce", "soci.view");'),
        ]);
        app(StatoPlugin::class)->accendi($this->manifesto($rotto), $versione);

        app(ProvaPlugin::class)->prova($this->manifesto($sano));

        // Lo stesso plugin, provato lui, non passa
        $this->expectExceptionMessage('«Altrui» porta a');
        app(ProvaPlugin::class)->prova($this->manifesto($rotto));
    }

    public function test_unendo_due_soci_una_riga_doppia_del_plugin_resta_con_un_avviso(): void
    {
        Schema::create('plugin_prova_tessere', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('intestatario')->constrained('soci')->cascadeOnDelete();
            $t->string('corso');
            $t->unique(['intestatario', 'corso']);
        });
        $associazione = Associazione::factory()->create()->id;
        [$principale, $doppia] = Socio::factory()->count(2)->create(['associazione_id' => $associazione])->all();
        foreach ([[$principale, 'yoga'], [$doppia, 'yoga'], [$doppia, 'nuoto']] as [$socio, $corso]) {
            DB::table('plugin_prova_tessere')->insert(['id' => (string) Str::uuid(), 'intestatario' => $socio->id, 'corso' => $corso]);
        }

        $esito = app(MergeSociService::class)->merge($principale, $doppia);

        $this->assertEqualsCanonicalizing(['yoga', 'nuoto'], DB::table('plugin_prova_tessere')->where('intestatario', $principale->id)->pluck('corso')->all());
        $this->assertSame(['yoga'], DB::table('plugin_prova_tessere')->where('intestatario', $doppia->id)->pluck('corso')->all());
        $this->assertStringContainsString('plugin_prova_tessere', implode(' ', $esito['avvisi']));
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
