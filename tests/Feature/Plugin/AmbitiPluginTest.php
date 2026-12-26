<?php

namespace Tests\Feature\Plugin;

use App\Http\Middleware\EnsurePluginAttivo;
use App\Models\AmbitoPlugin;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\TagAssociazione;
use App\Models\Utente;
use App\Plugin\Agganci;
use App\Plugin\DoveAttivo;
use App\Services\Plugin\AmbitiPlugin;
use App\Services\Plugin\PermessiPlugin;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Rotta;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;

/** Plugin attivi solo in alcune associazioni, scelte per tag o una per una. */
class AmbitiPluginTest extends TestCase
{
    use PluginDiProva;
    use RefreshDatabase;

    private const ROTTE = "<?php\nuse Illuminate\\Support\\Facades\\Route;\nRoute::get('/', fn () => 'Pagina del plugin')->middleware('can:plugin.{nome}.apri')->name('index');\nRoute::get('/socio/{socio}', fn () => 'ok')->middleware('can:plugin.{nome}.apri')->name('socio');\nRoute::post('/segna', fn () => 'ok')->middleware('can:plugin.{nome}.apri')->name('segna');\n";

    private const VOCI = '$a = app(\App\Plugin\Agganci::class); $a->voceMenu("Voce menu", "plugin.{nome}.index", "soci.view"); $a->azioneSocio("Voce scheda", "plugin.{nome}.socio", "plugin.{nome}.apri"); $a->azioneElencoSoci("Voce elenco", "plugin.{nome}.segna", "soci.view"); $a->sezioneImpostazioni("Voce impostazioni", "plugin.{nome}.index", "soci.view"); $a->voceMenu("Voce verso i soci", "soci.index", "soci.view"); \Illuminate\Support\Facades\Route::middleware(["web", "auth", "can:soci.view"])->get("/altrove-{nome}", fn () => "Altrove");';

    private string $nome;

    private Utente $dentro;

    private Utente $fuori;

    private AmbitiPlugin $ambiti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
        $this->app->useBootstrapPath($this->cartellaPlugin.'/bootstrap');
        (new RolesSeeder)->run();
        $this->nome = $this->acceso($this->plugin(
            ['permessi' => ['apri' => ['titolo' => 'Vedere le visite', 'ruoli' => ['segretario']]]],
            ['src/PluginProvider.php' => $this->provider(self::VOCI), 'routes/pannello.php' => self::ROTTE, 'public/stile.css' => 'a{}'],
        ));
        app(PermessiPlugin::class)->crea($this->manifesto($this->nome));
        $this->carica();
        $this->dentro = $this->amministratore();
        $this->fuori = $this->amministratore();
        $this->ambiti = app(AmbitiPlugin::class);
    }

    private function tag(string $nome, Utente ...$di): TagAssociazione
    {
        $tag = TagAssociazione::query()->create(['nome' => $nome]);
        $tag->associazioni()->sync(array_column($di, 'associazione_id'));

        return $tag;
    }

    private function super(?string $associazione = null): Utente
    {
        $super = tap(Utente::factory()->superAdmin()->create(), fn (Utente $u) => $u->assignRole('super_admin'));
        $this->actingAs($super)->withSession(['associazione_id' => $associazione]);

        return $super;
    }

    private function come(Utente $chi): static
    {
        return $this->actingAs($chi)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    /** @return list<bool> dentro, fuori */
    private function vale(): array
    {
        return [$this->ambiti->valeIn($this->nome, $this->dentro->associazione_id), $this->ambiti->valeIn($this->nome, $this->fuori->associazione_id)];
    }

    public function test_senza_una_scelta_vale_in_tutte_come_prima(): void
    {
        $this->assertNull($this->ambiti->limite($this->nome));
        $this->assertSame([true, true], $this->vale());
        $this->assertSame(2, $this->ambiti->associazioni($this->nome)->count());
        $this->come($this->fuori)->get("/plugin/{$this->nome}")->assertOk();
    }

    public function test_vale_per_i_tag_e_per_le_associazioni_scelte_insieme(): void
    {
        $terza = $this->amministratore();
        $tag = $this->tag('Sportive', $this->dentro);

        $this->ambiti->limita($this->nome, [$tag->id], []);
        $this->assertSame([true, false], $this->vale());

        $this->ambiti->limita($this->nome, [], [$this->fuori->associazione_id]);
        $this->assertSame([false, true], $this->vale());

        $this->ambiti->limita($this->nome, [$tag->id], [$this->fuori->associazione_id, $this->dentro->associazione_id]);
        $this->assertSame([true, true], $this->vale());
        $this->assertFalse($this->ambiti->valeIn($this->nome, $terza->associazione_id));
        $this->assertEqualsCanonicalizing([$this->dentro->associazione_id, $this->fuori->associazione_id], $this->ambiti->associazioni($this->nome)->pluck('id')->all());

        $this->ambiti->apriATutte($this->nome);
        $this->assertSame(3, $this->ambiti->associazioni($this->nome)->count());
    }

    public function test_un_plugin_sa_in_quali_associazioni_vale(): void
    {
        $spenta = Associazione::factory()->create(['attiva' => false]);
        $dove = app(DoveAttivo::class);
        $this->assertEqualsCanonicalizing([$this->dentro->associazione_id, $this->fuori->associazione_id], $dove->associazioni($this->nome)->modelKeys());

        $this->ambiti->limita($this->nome, [$this->tag('Sportive', $this->dentro)->id], [$spenta->id]);

        $this->assertSame([$this->dentro->associazione_id], $dove->associazioni($this->nome)->modelKeys());
        $this->assertTrue($dove->in($this->nome, $this->dentro->associazione_id));
        $this->assertFalse($dove->in($this->nome, $this->fuori->associazione_id));
    }

    public function test_chi_entra_nel_tag_lo_riceve_e_chi_esce_lo_perde(): void
    {
        $tag = $this->tag('Sportive', $this->dentro);
        $this->ambiti->limita($this->nome, [$tag->id], []);

        $tag->associazioni()->sync([$this->fuori->associazione_id]);

        $this->assertSame([false, true], $this->vale());
        $this->come($this->fuori)->get("/plugin/{$this->nome}")->assertOk();
        $this->come($this->dentro)->get("/plugin/{$this->nome}")->assertNotFound();
    }

    public function test_eliminato_l_ultimo_tag_non_vale_per_nessuno_e_non_torna_a_tutte(): void
    {
        $tag = $this->tag('Sportive', $this->dentro);
        $this->ambiti->limita($this->nome, [$tag->id], []);

        $tag->delete();

        $this->assertSame([false, false], $this->vale());
        $this->assertSame(0, $this->ambiti->associazioni($this->nome)->count());
        $this->super();
        $this->get(route('gestione-plugin.index'))->assertOk()->assertSee('Adesso in nessuna');
    }

    public function test_dove_non_vale_spariscono_voci_pagine_e_file(): void
    {
        $this->ambiti->limita($this->nome, [], [$this->dentro->associazione_id]);
        $pagine = fn (Utente $chi): array => [
            'Voce menu' => route('dashboard'),
            'Voce scheda' => route('soci.show', Socio::factory()->create(['associazione_id' => $chi->associazione_id])),
            'Voce elenco' => route('soci.index'),
            'Voce impostazioni' => route('configurazioni.index'),
        ];

        $this->come($this->dentro);
        foreach ($pagine($this->dentro) as $voce => $url) {
            $this->get($url)->assertOk()->assertSee($voce);
        }
        $this->get(route('dashboard'))->assertSee('Voce verso i soci');
        $this->get("/altrove-{$this->nome}")->assertOk();
        $this->get("/plugin/{$this->nome}")->assertOk();
        $this->get("/plugin/{$this->nome}/risorse/stile.css")->assertOk();

        $this->come($this->fuori);
        foreach ($pagine($this->fuori) as $voce => $url) {
            $this->get($url)->assertOk()->assertDontSee($voce);
        }
        // Anche una voce che porta altrove e una pagina con un permesso del gestionale
        $this->get(route('dashboard'))->assertDontSee('Voce verso i soci');
        $this->get("/altrove-{$this->nome}")->assertNotFound();
        $this->get("/plugin/{$this->nome}")->assertNotFound();
        $this->post("/plugin/{$this->nome}/segna")->assertNotFound();
        $this->get("/plugin/{$this->nome}/risorse/stile.css")->assertNotFound();
    }

    public function test_con_le_rotte_in_cache_il_plugin_si_carica_senza_rileggerle_tutte(): void
    {
        // In cache il controllo c'è già: è nelle rotte del plugin quando la cache si scrive
        foreach (["plugin/{$this->nome}", "altrove-{$this->nome}"] as $indirizzo) {
            $rotta = collect(Route::getRoutes()->getRoutes())->firstOrFail(fn (Rotta $r): bool => $r->uri() === $indirizzo);
            $this->assertSame(1, count(array_keys($rotta->gatherMiddleware(), EnsurePluginAttivo::class.':'.$this->nome, true)));
        }

        $altro = $this->acceso($this->plugin());
        $this->app->instance('routes.cached', true);
        $rotte = Mockery::mock(RouteCollection::class)->makePartial();
        // setRoutes le legge una volta: il divieto vale da qui in poi
        Route::setRoutes($rotte);
        $rotte->shouldNotReceive('getRoutes');

        $this->assertContains($altro, array_keys($this->carica()->caricati()));
    }

    public function test_il_permesso_conta_solo_dove_il_plugin_vale(): void
    {
        $permesso = "plugin.{$this->nome}.apri";
        $this->ambiti->limita($this->nome, [], [$this->dentro->associazione_id]);

        $this->assertTrue($this->dentro->can($permesso));
        $this->assertTrue($this->dentro->hasPermissionTo($permesso));
        $this->assertFalse($this->fuori->can($permesso));
        $this->assertFalse($this->fuori->hasPermissionTo($permesso));
        $this->assertFalse($this->fuori->hasAnyPermission([$permesso]));
        // Quelli del gestionale non cambiano, e uno che non esiste resta un errore
        $this->assertTrue($this->fuori->can('soci.view'));
        $this->expectException(PermissionDoesNotExist::class);
        $this->fuori->hasPermissionTo('plugin.non-ce.apri');
    }

    public function test_per_il_super_admin_conta_l_associazione_aperta(): void
    {
        $this->ambiti->limita($this->nome, [], [$this->dentro->associazione_id]);

        $super = $this->super($this->fuori->associazione_id);
        // Anche se è collegato a un'altra, in cui il plugin vale
        $super->forceFill(['associazione_id' => $this->dentro->associazione_id])->save();
        $this->get("/plugin/{$this->nome}")->assertNotFound();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Voce menu');

        $this->withSession(['associazione_id' => $this->dentro->associazione_id]);
        $this->get("/plugin/{$this->nome}")->assertOk();
        $this->get(route('dashboard'))->assertOk()->assertSee('Voce menu');
    }

    public function test_senza_associazione_aperta_il_super_admin_non_e_limitato(): void
    {
        $super = $this->super();
        session()->forget('associazione_id');
        $this->ambiti->limita($this->nome, [], []);

        $this->assertTrue($this->ambiti->valePer($this->nome, $super));
        $this->assertFalse($this->ambiti->valePer($this->nome, $this->dentro));
        // Chi non ha un'associazione e non è super admin invece resta fuori
        $this->ambiti->apriATutte($this->nome);
        $this->assertTrue($this->ambiti->valePer($this->nome, $this->dentro));
        $this->dentro->associazione_id = null;
        $this->assertFalse($this->ambiti->valePer($this->nome, $this->dentro));
        $this->get("/plugin/{$this->nome}")->assertRedirect(route('dashboard'));
    }

    public function test_la_tabella_delle_cariche_mostra_solo_i_plugin_di_quell_associazione(): void
    {
        $this->ambiti->limita($this->nome, [], [$this->dentro->associazione_id]);

        $this->come($this->dentro)->get(route('ruoli.index'))->assertOk()->assertSee('Vedere le visite');
        $this->come($this->fuori)->get(route('ruoli.index'))->assertOk()->assertDontSee('Vedere le visite');
    }

    public function test_il_super_admin_sceglie_dalla_pagina_dei_plugin(): void
    {
        $tag = $this->tag('Sportive', $this->dentro);
        $super = $this->super();
        $this->get(route('gestione-plugin.index'))->assertOk()->assertSee('In quali associazioni')->assertSee('Sportive (1)')
            ->assertSee('id="tutte-'.$this->nome.'" checked', false)->assertDontSee('data-testid="comprese"', false);

        $this->put(route('gestione-plugin.ambito', $this->nome), ['ambito' => 'alcune', 'tag' => [$tag->id]])
            ->assertRedirect(route('gestione-plugin.index'))->assertSessionHas('success', 'Associazioni di «Plugin di prova» salvate.');
        $this->assertSame([true, false], $this->vale());
        $this->get(route('gestione-plugin.index'))->assertSee('Adesso in '.$this->dentro->associazione->nome.'.')
            ->assertSee('id="t-'.$this->nome.'-'.$tag->id.'" checked', false)->assertSee('id="alcune-'.$this->nome.'" checked', false);

        $riga = Activity::query()->where('description', 'Associazioni di un plugin cambiate')->sole();
        $this->assertSame(['plugin' => $this->nome, 'ambito' => 'alcune', 'tag' => ['Sportive'], 'associazioni' => []], $riga->properties->all());
        $this->assertTrue($riga->causer->is($super));

        // Con «Tutte» le caselle rimaste spuntate non contano
        $this->put(route('gestione-plugin.ambito', $this->nome), ['ambito' => 'tutte', 'tag' => [$tag->id]])->assertSessionHasNoErrors();
        $this->assertSame([true, true], $this->vale());
        $this->assertSame(0, AmbitoPlugin::query()->count());
    }

    public function test_solo_alcune_vuole_almeno_una_scelta_che_esiste(): void
    {
        $this->super();
        $url = route('gestione-plugin.ambito', $this->nome);

        $this->put($url, ['ambito' => 'alcune'])->assertSessionHasErrorsIn('ambito-'.$this->nome, ['tag' => 'Scegli almeno un tag o un\'associazione, oppure «Tutte le associazioni».']);
        $this->put($url, ['ambito' => 'alcune', 'tag' => [(string) Str::uuid()]])->assertSessionHasErrorsIn('ambito-'.$this->nome, 'tag.0');
        $this->put($url, ['ambito' => 'alcune', 'associazioni' => [(string) Str::uuid()]])->assertSessionHasErrorsIn('ambito-'.$this->nome, 'associazioni.0');
        $this->put($url, ['ambito' => 'forse'])->assertSessionHasErrorsIn('ambito-'.$this->nome, 'ambito');
        $this->put($url, [])->assertSessionHasErrorsIn('ambito-'.$this->nome, 'ambito');
        $this->assertSame(0, AmbitoPlugin::query()->count());

        // La pagina torna con l'errore e la risposta data
        $this->followingRedirects()->from(route('gestione-plugin.index'))->put($url, ['ambito' => 'alcune'])
            ->assertOk()->assertSee('<a href="#plugin-'.$this->nome.'" class="alert-link">«Plugin di prova» non è stato salvato</a>: Scegli almeno un tag', false)->assertSee('id="alcune-'.$this->nome.'" checked', false);
        $this->put(route('gestione-plugin.ambito', 'non-ce'), ['ambito' => 'tutte'])->assertNotFound();
    }

    public function test_un_amministratore_non_cambia_dove_vale_un_plugin(): void
    {
        $this->come($this->dentro)->put(route('gestione-plugin.ambito', $this->nome), ['ambito' => 'alcune', 'associazioni' => [$this->dentro->associazione_id]])->assertForbidden();
        $this->assertSame([true, true], $this->vale());
    }

    public function test_con_una_sola_associazione_non_si_propone_la_scelta(): void
    {
        Associazione::query()->whereKeyNot($this->dentro->associazione_id)->delete();
        $this->super();
        $this->get(route('gestione-plugin.index'))->assertOk()->assertDontSee('In quali associazioni');

        // Ma chi l'aveva già limitato la può ancora cambiare
        $this->ambiti->limita($this->nome, [], []);
        $this->get(route('gestione-plugin.index'))->assertOk()->assertSee('In quali associazioni');
    }

    public function test_la_pagina_dei_tag_dice_quali_plugin_perdono_le_associazioni(): void
    {
        $sportive = $this->tag('Sportive', $this->dentro);
        $padova = $this->tag('Padova');
        $this->ambiti->limita($this->nome, [$sportive->id], []);

        $this->assertSame([$this->nome], $this->ambiti->conTag($sportive));
        $this->assertSame([], $this->ambiti->conTag($padova));
        $this->super();
        $pagina = $this->get(route('associazioni.tag.index'))->assertOk()
            ->assertSee('Plugin assegnati a questo tag: Plugin di prova.')
            ->assertSee('Eliminare il tag «Padova»? Le associazioni restano."', false)
            ->assertSee('Eliminare il tag «Sportive»? Le associazioni restano, ma perdono i plugin assegnati solo a questo tag (Plugin di prova)."', false);
        $this->assertSame(1, substr_count((string) $pagina->getContent(), 'Plugin assegnati a questo tag'));

        // Tolta la cartella non c'è più niente da perdere
        File::deleteDirectory($this->manifesto($this->nome)->cartella);
        $this->get(route('associazioni.tag.index'))->assertOk()->assertDontSee('Plugin assegnati a questo tag');
    }

    public function test_spento_e_riacceso_tiene_la_scelta(): void
    {
        $this->ambiti->limita($this->nome, [], [$this->dentro->associazione_id]);
        $this->super();

        $this->post(route('gestione-plugin.spegni', $this->nome))->assertSessionHas('success');
        $this->acceso($this->nome);

        $this->assertSame([true, false], $this->vale());
    }

    public function test_l_elenco_da_terminale_dice_in_quante_associazioni_vale(): void
    {
        $this->artisan('plugin:elenco')->assertSuccessful()->expectsTable(['Plugin', 'Versione', 'Stato', 'Associazioni', 'Motivo'], [[$this->nome, '1.0.0', 'acceso', 'tutte', '']]);

        $this->ambiti->limita($this->nome, [], [$this->dentro->associazione_id]);
        $this->artisan('plugin:elenco')->assertSuccessful()->expectsTable(['Plugin', 'Versione', 'Stato', 'Associazioni', 'Motivo'], [[$this->nome, '1.0.0', 'acceso', '1', '']]);
    }

    public function test_il_nome_del_plugin_si_ricava_da_rotte_e_permessi(): void
    {
        $this->assertSame('registro-visite', AmbitiPlugin::pluginDi('plugin.registro-visite.apri'));
        $this->assertNull(AmbitiPlugin::pluginDi('soci.view'));
        $this->assertNull(AmbitiPlugin::pluginDi('plugin.risorsa'));
        $this->assertNull(AmbitiPlugin::pluginDi('gestione-plugin.index'));
    }

    public function test_una_voce_del_gestionale_non_dipende_dai_plugin(): void
    {
        $this->ambiti->limita($this->nome, [], []);
        app(Agganci::class)->voceMenu('Di un file del gestionale', 'soci.index', 'soci.view');

        $this->come($this->fuori)->get(route('dashboard'))->assertOk()->assertSee('Di un file del gestionale')->assertDontSee('Voce menu');
        auth()->logout();
        $this->assertSame([], app(Agganci::class)->visibili(Agganci::MENU));
    }

    public function test_durante_un_aggiornamento_senza_la_tabella_vale_in_tutte(): void
    {
        $prima = config('database.default');
        config(['database.connections.vuoto' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'vuoto']);
        try {
            $this->assertNull($this->ambiti->limite($this->nome));

            // Un altro errore invece non apre il plugin a tutti
            Schema::create('ambiti_plugin', fn (Blueprint $t) => $t->id());
            try {
                $this->ambiti->limite($this->nome);
                $this->fail('Doveva fermarsi.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('plugin', $e->getMessage());
            }
        } finally {
            config(['database.default' => $prima]);
        }
    }
}
