<?php

namespace Tests\Feature\Plugin;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Plugin\AmbitiPlugin;
use App\Services\Plugin\GestionePlugin;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;

/**
 * Il plugin della guida, docs/esempi/plugin/registro-visite, acceso davvero:
 * se un cambio nel gestionale lo rompe, romperebbe anche quelli degli altri (#206).
 */
class PluginDiEsempioTest extends TestCase
{
    use PluginDiProva;
    use RefreshDatabase;

    private Utente $segretario;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
        $this->app->useBootstrapPath($this->cartellaPlugin.'/bootstrap');
        config(['plugin.percorso' => base_path('docs/esempi/plugin'), 'update.version' => trim(File::get(base_path('VERSION')))]);
        (new RolesSeeder)->run();
        app(GestionePlugin::class)->accendi('registro-visite');
        $this->carica();

        $this->segretario = $this->persona('segretario');
        $this->socio = Socio::factory()->create(['associazione_id' => $this->segretario->associazione_id, 'nome' => 'Ada', 'cognome' => 'Neri']);
    }

    private function persona(string $ruolo): Utente
    {
        $utente = Utente::factory()->operatore()->create(isset($this->segretario) ? ['associazione_id' => $this->segretario->associazione_id] : []);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function come(Utente $chi): static
    {
        return $this->actingAs($chi)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    public function test_dalla_scheda_del_socio_si_segna_una_visita(): void
    {
        $pagina = route('plugin.registro-visite.socio', $this->socio);
        $this->come($this->segretario)->get(route('soci.show', $this->socio))->assertOk()->assertSee($pagina);
        $this->get($pagina)->assertOk()->assertSee('Nessuna visita');

        $this->post(route('plugin.registro-visite.segna'), ['soci_ids' => [$this->socio->id], 'nota' => 'Rinnovo'])->assertSessionHas('success', 'Visita segnata.');

        $this->get($pagina)->assertOk()->assertSee('Rinnovo');
        $this->get(route('plugin.registro-visite.index'))->assertOk()->assertSee('Rinnovo');
        $this->get('/plugin/registro-visite/risorse/visite.css')->assertOk();
    }

    public function test_dall_elenco_se_ne_segnano_piu_insieme_con_la_nota_delle_impostazioni(): void
    {
        $admin = $this->amministratore(['associazione_id' => $this->segretario->associazione_id]);
        $this->come($admin)->get(route('configurazioni.index'))->assertOk()->assertSee(route('plugin.registro-visite.impostazioni'));
        $this->post(route('plugin.registro-visite.salva'), ['nota' => 'In sede'])->assertSessionHas('success');
        $this->post(route('plugin.registro-visite.salva'), ['nota' => 'Allo sportello'])->assertSessionHas('success');
        $this->assertSame(1, DB::table('plugin_registro_visite_impostazioni')->count());
        $this->get(route('plugin.registro-visite.impostazioni'))->assertOk()->assertSee('Allo sportello');

        $altro = Socio::factory()->create(['associazione_id' => $this->segretario->associazione_id]);
        $this->come($this->segretario)->get(route('soci.index'))->assertOk()->assertSee('Segna una visita oggi');
        $this->post(route('plugin.registro-visite.segna'), ['soci_ids' => [$this->socio->id, $altro->id]])->assertSessionHas('success', '2 visite segnate.');

        $this->assertSame(['Allo sportello'], DB::table('plugin_registro_visite_visite')->distinct()->pluck('nota')->all());
    }

    public function test_ognuno_vede_solo_la_sua_associazione_e_solo_con_il_permesso(): void
    {
        $this->come($this->segretario)->post(route('plugin.registro-visite.segna'), ['soci_ids' => [$this->socio->id], 'nota' => 'Nostra']);

        $volontario = $this->persona('volontario');
        $this->come($volontario)->get(route('plugin.registro-visite.index'))->assertForbidden();
        $this->come($this->segretario)->get(route('plugin.registro-visite.impostazioni'))->assertForbidden();

        $altrove = $this->amministratore(['associazione_id' => Associazione::factory()->create()->id]);
        $this->come($altrove)->get(route('plugin.registro-visite.index'))->assertOk()->assertDontSee('Nostra');
        $this->get(route('plugin.registro-visite.socio', $this->socio))->assertNotFound();
        $this->post(route('plugin.registro-visite.segna'), ['soci_ids' => [$this->socio->id]])->assertSessionHasErrors('soci_ids');
        $this->assertSame(1, DB::table('plugin_registro_visite_visite')->count());
    }

    public function test_unendo_due_schede_doppie_le_visite_passano_a_quella_che_resta(): void
    {
        $doppia = Socio::factory()->create(['associazione_id' => $this->segretario->associazione_id]);
        $this->come($this->segretario)->post(route('plugin.registro-visite.segna'), ['soci_ids' => [$doppia->id], 'nota' => 'Dalla doppia']);

        // Anche a plugin spento: i dati restano e non si devono perdere
        app(GestionePlugin::class)->spegni('registro-visite');
        $esito = app(MergeSociService::class)->merge($this->socio, $doppia);

        $this->assertSame([], $esito['avvisi']);
        $this->assertSame([$this->socio->id], DB::table('plugin_registro_visite_visite')->pluck('socio_id')->all());
    }

    public function test_eliminando_il_socio_per_sempre_spariscono_le_sue_visite(): void
    {
        $this->come($this->segretario)->post(route('plugin.registro-visite.segna'), ['soci_ids' => [$this->socio->id]]);

        DB::table('soci')->where('id', $this->socio->id)->delete();

        $this->assertSame(0, DB::table('plugin_registro_visite_visite')->count());
    }

    public function test_le_visite_vecchie_si_cancellano_solo_dove_il_plugin_vale_e_lo_si_e_scelto(): void
    {
        $visita = fn (Socio $socio, string $giorno): bool => DB::table('plugin_registro_visite_visite')->insert(['id' => (string) Str::uuid(), 'associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id, 'giorno' => $giorno]);
        $rimaste = fn (Socio $socio): array => array_map(fn (string $g): string => substr($g, 0, 10), DB::table('plugin_registro_visite_visite')->where('socio_id', $socio->id)->orderBy('giorno')->pluck('giorno')->all());
        [$senzaScelta, $escluso] = Socio::factory()->count(2)->sequence(fn (): array => ['associazione_id' => Associazione::factory()->create()->id])->create()->all();
        $this->travelTo('2027-03-31 10:00:00');
        foreach ([$this->socio, $senzaScelta, $escluso] as $socio) {
            $visita($socio, '2027-02-27');
            $visita($socio, '2027-02-28');
        }

        $admin = $this->amministratore(['associazione_id' => $this->segretario->associazione_id]);
        $this->come($admin)->post(route('plugin.registro-visite.salva'), ['mesi' => '0'])->assertSessionHasErrors('mesi');
        $this->post(route('plugin.registro-visite.salva'), ['nota' => '', 'mesi' => '1'])->assertSessionHasNoErrors();
        $this->get(route('plugin.registro-visite.impostazioni'))->assertOk()->assertSee('name="mesi" min="1" max="120" value="1"', false);
        $this->come($this->amministratore(['associazione_id' => $escluso->associazione_id]))->post(route('plugin.registro-visite.salva'), ['mesi' => '1'])->assertSessionHasNoErrors();
        app(AmbitiPlugin::class)->limita('registro-visite', [], [$this->socio->associazione_id, $senzaScelta->associazione_id]);

        // Il comando si aggiunge a quelli di artisan, già pronti prima del plugin
        session()->flush();
        auth()->logout();
        app(Kernel::class)->setArtisan(null);
        $this->artisan('registro-visite:cancella-vecchie')->assertSuccessful()->expectsOutput('Visite cancellate: 1.');

        $this->assertSame(['2027-02-28'], $rimaste($this->socio));
        $this->assertSame(['2027-02-27', '2027-02-28'], $rimaste($senzaScelta));
        $this->assertSame(['2027-02-27', '2027-02-28'], $rimaste($escluso));
    }

    public function test_la_cancellazione_parte_ogni_notte(): void
    {
        $comandi = array_filter(app(Schedule::class)->events(), fn ($e): bool => str_contains((string) $e->command, 'registro-visite:cancella-vecchie'));

        $this->assertSame(['40 3 * * *'], array_values(array_map(fn ($e): string => $e->expression, $comandi)));
    }
}
