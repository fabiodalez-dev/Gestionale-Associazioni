<?php

namespace Tests\Feature\Plugin;

use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Plugin\GestionePlugin;
use App\Services\Plugin\PluginNonValido;
use App\Services\Plugin\ProvaPlugin;
use App\Services\Plugin\StatoPlugin;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;

/** Pagina «Plugin» del super admin (#206). La prova di avvio vera è in GestionePluginTest. */
class PaginaPluginTest extends TestCase
{
    use PluginDiProva;
    use RefreshDatabase;

    private const PERMESSI = ['permessi' => ['apri' => ['titolo' => 'Vedere le visite', 'ruoli' => ['segretario']]]];

    private Utente $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
        $this->app->useBootstrapPath($this->cartellaPlugin.'/bootstrap');
        (new RolesSeeder)->run();
        $this->super = Utente::factory()->superAdmin()->create();
    }

    private function prova(?string $errore = null): void
    {
        $this->mock(ProvaPlugin::class)->shouldReceive('prova')->andReturnUsing(function () use ($errore): void {
            if ($errore !== null) {
                throw new PluginNonValido($errore);
            }
        });
    }

    private function permesso(string $ruolo, string $nome): bool
    {
        return Role::findByName($ruolo)->hasPermissionTo("plugin.{$nome}.apri");
    }

    public function test_solo_il_super_admin_vede_la_pagina_la_voce_di_menu_e_usa_i_pulsanti(): void
    {
        $nome = $this->plugin();
        $this->prova();
        $this->get(route('gestione-plugin.index'))->assertRedirect(route('login'));

        $admin = $this->amministratore();
        $this->actingAs($admin);
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('gestione-plugin.index'));
        $this->get(route('gestione-plugin.index'))->assertForbidden();
        $this->post(route('gestione-plugin.accendi', $nome))->assertForbidden();
        $this->post(route('gestione-plugin.spegni', $nome))->assertForbidden();
        $this->put(route('gestione-plugin.permessi', $nome))->assertForbidden();
        $this->assertSame([], app(StatoPlugin::class)->accesi());

        $this->actingAs($this->super)->get(route('gestione-plugin.index'))->assertOk()
            ->assertSee('Plugin di prova')
            ->assertSee('href="'.route('gestione-plugin.index').'"', false);
    }

    public function test_la_pagina_dice_lo_stato_di_ognuno_con_il_motivo(): void
    {
        $this->actingAs($this->super)->get(route('gestione-plugin.index'))->assertSee('nessun plugin');

        $spento = $this->plugin(['titolo' => 'Uno spento', 'autore' => '<b>Circolo</b>']);
        $rotto = $this->plugin(['versione' => 'boh']);
        $fermato = $this->plugin();
        app(StatoPlugin::class)->spegni($fermato, 'Classe <i>mancante</i>');
        $cambiato = $this->plugin();
        app(StatoPlugin::class)->accendi($this->manifesto($cambiato), '0.16.0');

        $pagina = $this->get(route('gestione-plugin.index'))->assertOk()
            ->assertSee(['Uno spento', '<b>Circolo</b>', 'dalla 0.17.0 alla 0.18', 'Classe <i>mancante</i>', 'Fermato per un errore', 'In attesa della verifica', 'Non valido']);

        $pagina->assertSee(route('gestione-plugin.accendi', $spento))->assertDontSee(route('gestione-plugin.spegni', $spento));
        $pagina->assertSee(route('gestione-plugin.accendi', $fermato));
        $pagina->assertSee(route('gestione-plugin.spegni', $cambiato));
        $pagina->assertDontSee(route('gestione-plugin.accendi', $rotto));
    }

    public function test_avvisa_se_ci_sono_piu_associazioni_e_se_i_plugin_sono_spenti_dal_file_env(): void
    {
        $this->assertLessThan(2, Associazione::query()->count());
        $this->actingAs($this->super)->get(route('gestione-plugin.index'))->assertOk()->assertDontSee('di tutte le associazioni di questa')->assertDontSee('PLUGIN_ATTIVI');

        Associazione::factory()->count(2)->create();
        config(['plugin.attivi' => false]);
        $nome = $this->plugin();
        $this->get(route('gestione-plugin.index'))->assertSee('di tutte le associazioni di questa')->assertSee('PLUGIN_ATTIVI')->assertDontSee(route('gestione-plugin.accendi', $nome));
    }

    public function test_si_accende_e_si_spegne_dalla_pagina_e_resta_nel_registro(): void
    {
        $this->prova();
        $nome = $this->plugin();
        $this->actingAs($this->super);

        $this->post(route('gestione-plugin.accendi', $nome), ['password' => 'password'])->assertRedirect(route('gestione-plugin.index'))->assertSessionHas('success', '«Plugin di prova» è acceso.');
        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());
        $this->post(route('gestione-plugin.spegni', $nome))->assertSessionHas('success');
        $this->assertSame([], app(StatoPlugin::class)->accesi());

        $this->assertSame(['acceso', 'spento'], Activity::query()->where('log_name', 'accessi')->where('causer_id', $this->super->id)->where('properties->plugin', $nome)->orderBy('id')->pluck('event')->all());
        $this->post(route('gestione-plugin.spegni', 'non-ce'))->assertNotFound();
    }

    public function test_se_la_prova_non_riesce_la_pagina_dice_perche_e_resta_spento(): void
    {
        $this->prova('La prova di avvio non è riuscita: classe mancante');
        $nome = $this->plugin();

        $this->actingAs($this->super)->post(route('gestione-plugin.accendi', $nome), ['password' => 'password'])->assertSessionHas('error', 'La prova di avvio non è riuscita: classe mancante');

        $this->assertSame([], app(StatoPlugin::class)->accesi());
        $this->assertSame(0, Activity::query()->where('event', 'acceso')->count());
    }

    public function test_se_lo_stato_non_si_scrive_spegni_lo_dice(): void
    {
        $nome = $this->acceso($this->plugin());
        File::delete(config('plugin.stato').'.lock');
        File::makeDirectory(config('plugin.stato').'.lock');

        $this->actingAs($this->super)->post(route('gestione-plugin.spegni', $nome))->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'controlla i permessi'));
    }

    public function test_i_permessi_nuovi_si_scelgono_solo_dopo_la_verifica(): void
    {
        $this->prova();
        $nome = $this->plugin(self::PERMESSI);
        app(GestionePlugin::class)->accendi($nome);
        // Versione nuova copiata sul server, con un permesso in più
        $this->plugin(['versione' => '1.1.0', 'permessi' => self::PERMESSI['permessi'] + ['elimina' => ['titolo' => 'Eliminare le visite', 'ruoli' => []]]], nome: $nome);
        $this->actingAs($this->super)->get(route('gestione-plugin.index'))->assertSee('Vedere le visite')->assertDontSee('Eliminare le visite');

        app(GestionePlugin::class)->verifica();

        $this->get(route('gestione-plugin.index'))->assertSee('Vedere le visite')->assertSee('Eliminare le visite');
    }

    public function test_un_plugin_acceso_con_la_cartella_sparita_si_puo_spegnere(): void
    {
        $nome = $this->acceso($this->plugin());
        File::deleteDirectory($this->cartellaPlugin.'/plugins/'.$nome);
        $this->carica();

        $this->actingAs($this->super)->get(route('gestione-plugin.index'))->assertOk()->assertSee(route('gestione-plugin.spegni', $nome));
        $this->post(route('gestione-plugin.spegni', $nome))->assertSessionHas('success');

        $this->assertSame([], app(StatoPlugin::class)->accesi());
    }

    public function test_si_sceglie_quali_cariche_hanno_ogni_permesso(): void
    {
        $this->prova();
        $nome = $this->plugin(self::PERMESSI);
        $this->actingAs($this->super)->get(route('gestione-plugin.index'))->assertDontSee('Chi lo può usare');
        app(GestionePlugin::class)->accendi($nome);
        $this->assertTrue($this->permesso('segretario', $nome));
        $this->get(route('gestione-plugin.index'))->assertSee(['Chi lo può usare', 'Vedere le visite']);

        $this->put(route('gestione-plugin.permessi', $nome), ['ruoli' => ['apri' => ['tesoriere']]])->assertSessionHas('success');

        $this->assertFalse($this->permesso('segretario', $nome));
        $this->assertTrue($this->permesso('tesoriere', $nome));
        // Anche senza nessuna casella gli amministratori restano
        $this->put(route('gestione-plugin.permessi', $nome))->assertSessionHas('success');
        $this->assertFalse($this->permesso('tesoriere', $nome));
        $this->assertTrue($this->permesso('admin_associazione', $nome));
        $this->assertTrue($this->permesso('super_admin', $nome));
    }

    public function test_carica_o_permesso_inventati_si_rifiutano(): void
    {
        $this->prova();
        $nome = $this->plugin(self::PERMESSI);
        app(GestionePlugin::class)->accendi($nome);
        $this->actingAs($this->super);

        $this->put(route('gestione-plugin.permessi', $nome), ['ruoli' => ['apri' => ['super_admin']]])->assertSessionHasErrors('ruoli.apri.0');
        $this->put(route('gestione-plugin.permessi', $nome), ['ruoli' => ['soci' => ['tesoriere']]])->assertSessionHasErrors('ruoli');
        $this->put(route('gestione-plugin.permessi', 'non-ce'))->assertNotFound();

        $this->assertTrue($this->permesso('segretario', $nome));
    }

    public function test_la_tabella_delle_cariche_mostra_i_permessi_dei_plugin_accesi(): void
    {
        $this->prova();
        $nome = $this->plugin(self::PERMESSI);
        app(GestionePlugin::class)->accendi($nome);
        $admin = $this->amministratore();
        $this->actingAs($admin)->get(route('ruoli.index'))->assertOk()->assertDontSee('Plugin di prova: Vedere le visite');

        $this->carica();
        $this->get(route('ruoli.index'))->assertOk()->assertSee('Plugin di prova: Vedere le visite');
    }
}
