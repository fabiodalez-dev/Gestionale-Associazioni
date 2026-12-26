<?php

namespace Tests\Feature\Plugin;

use App\Health\PluginCheck;
use App\Models\Utente;
use App\Services\Plugin\GestionePlugin;
use App\Services\Plugin\MigrazioniPlugin;
use App\Services\Plugin\PluginNonValido;
use App\Services\Plugin\ProvaImpossibile;
use App\Services\Plugin\ProvaPlugin;
use App\Services\Plugin\StatoPlugin;
use App\Support\LockNominato;
use App\Support\RuoliAssociazione;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;

/** Accendere, spegnere e riprovare: la prova di avvio è quella vera, in un altro processo (#206). */
class GestionePluginTest extends TestCase
{
    use PluginDiProva;
    use RefreshDatabase;

    private const TABELLA = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('TABELLA', fn (Blueprint $t) => $t->id());
            }
        };
        PHP;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
        // Le cache vere di questa cartella non si toccano
        $this->app->useBootstrapPath($this->cartellaPlugin.'/bootstrap');
        (new RolesSeeder)->run();
    }

    private function versioneVera(): string
    {
        // Il processo della prova legge VERSION, non la configurazione di questa prova
        return trim(File::get(base_path('VERSION')));
    }

    private function finta(?PluginNonValido $errore = null): void
    {
        $this->mock(ProvaPlugin::class)->shouldReceive('prova')->andReturnUsing(function () use ($errore): void {
            if ($errore !== null) {
                throw $errore;
            }
        });
    }

    public function test_un_plugin_sano_passa_la_prova_vera_e_si_accende_con_tabelle_e_permessi(): void
    {
        config(['update.version' => $this->versioneVera()]);
        $nome = $this->plugin(
            ['gestionale_da' => '0.1.0', 'gestionale_fino' => '99.0', 'permessi' => ['apri' => ['titolo' => 'Aprire', 'ruoli' => ['segretario']]]],
            [
                'database/migrations/2026_01_01_000000_create_visite_table.php' => str_replace('TABELLA', 'plugin_visite', self::TABELLA),
                'routes/pannello.php' => "<?php\nIlluminate\\Support\\Facades\\Route::get('/', fn () => 'ok')->middleware('can:plugin.{nome}.apri')->name('index');\n",
                'src/Visite/Conta.php' => "<?php\nnamespace {spazio}\\Visite;\nclass Conta {}\n",
            ],
        );
        $prima = DB::table('migrations')->count();

        $this->artisan('plugin:accendi', ['nome' => $nome])->assertSuccessful()->expectsOutputToContain('è acceso');

        $this->assertSame([$nome => ['versione' => '1.0.0', 'gestionale' => $this->versioneVera()]], app(StatoPlugin::class)->accesi());
        $this->assertTrue(Schema::hasTable('plugin_visite'));
        // Il registro del programma resta com'era: lo usano gli archivi delle associazioni
        $this->assertSame($prima, DB::table('migrations')->count());
        $this->assertSame(["{$nome}/2026_01_01_000000_create_visite_table"], DB::table(MigrazioniPlugin::TABELLA)->pluck('migration')->all());
        $con = Role::query()->whereHas('permissions', fn ($q) => $q->where('name', "plugin.{$nome}.apri"))->pluck('name')->sort()->values()->all();
        $this->assertSame(['admin_associazione', 'segretario', 'super_admin'], $con);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function rotti(): array
    {
        $rotta = fn (string $r): string => "<?php\nIlluminate\\Support\\Facades\\Route::get('/', fn () => 'ok'){$r};\n";

        return [
            // Il caso tipico dopo un aggiornamento: errore fatale, nessun try/catch lo ferma
            'metodo non compatibile' => [['src/Regola.php' => "<?php\nnamespace {spazio};\nclass Regola extends \\Illuminate\\Support\\ServiceProvider { public function register(int \$a): string { return ''; } }\n"], 'must be compatible'],
            'errore di sintassi' => [['src/Rotta.php' => "<?php\nnamespace {spazio};\nclass Rotta { public function }\n"], 'syntax error'],
            'chiude il programma' => [['src/PluginProvider.php' => "<?php\nnamespace {spazio};\nexit(0);\n"], 'ha chiuso il programma'],
            'classe con un altro nome' => [['src/Uno.php' => "<?php\nnamespace {spazio};\nclass Due {}\n"], 'src/Uno.php'],
            'pagina aperta a tutti' => [['routes/pannello.php' => $rotta('')], 'non dice chi la può aprire'],
            'pagina fuori dal suo indirizzo aperta a chiunque' => [['src/PluginProvider.php' => "<?php\nnamespace {spazio};\nclass PluginProvider extends \\Illuminate\\Support\\ServiceProvider { public function boot(): void { \\Illuminate\\Support\\Facades\\Route::get('/libera', fn () => 'ok'); } }\n"], 'La pagina libera non dice'],
            'file che manca' => [['src/PluginProvider.php' => "<?php\nnamespace {spazio};\nclass PluginProvider extends \\Illuminate\\Support\\ServiceProvider { public function boot(): void { require __DIR__.'/non-ce.php'; } }\n"], 'non-ce.php'],
            'migration sbagliata' => [['database/migrations/2026_01_01_000000_x.php' => '<?php return true;'], 'La migration'],
        ];
    }

    /** @param  array<string, string>  $file */
    #[DataProvider('rotti')]
    public function test_un_plugin_rotto_non_passa_la_prova_vera_e_resta_spento(array $file, string $atteso): void
    {
        config(['update.version' => $this->versioneVera()]);
        $nome = $this->plugin(['gestionale_da' => '0.1.0', 'gestionale_fino' => '99.0'], $file);

        try {
            app(GestionePlugin::class)->accendi($nome);
            $this->fail('Non doveva accendersi.');
        } catch (PluginNonValido $e) {
            $this->assertStringContainsString($atteso, $e->getMessage());
            $this->assertNotInstanceOf(ProvaImpossibile::class, $e);
        }

        $this->assertSame([], app(StatoPlugin::class)->accesi());
        $this->assertFalse(Schema::hasTable(MigrazioniPlugin::TABELLA));
    }

    public function test_con_le_rotte_in_cache_la_prova_controlla_lo_stesso_le_pagine(): void
    {
        config(['update.version' => $this->versioneVera()]);
        $nome = $this->plugin(['gestionale_da' => '0.1.0', 'gestionale_fino' => '99.0'], ['routes/pannello.php' => "<?php\nIlluminate\\Support\\Facades\\Route::get('/', fn () => 'ok');\n"]);
        // Il processo della prova eredita l'ambiente: la cache finta gli arriva da qui
        $cache = $this->cartellaPlugin.'/rotte.php';
        File::put($cache, '<?php app("router")->setCompiledRoutes(["compiled" => [false, [], [], [], null], "attributes" => []]);');
        $prima = $_SERVER['APP_ROUTES_CACHE'] ?? null;
        $_SERVER['APP_ROUTES_CACHE'] = $_ENV['APP_ROUTES_CACHE'] = $cache;
        try {
            $this->expectException(PluginNonValido::class);
            $this->expectExceptionMessage('non dice chi la può aprire');
            app(ProvaPlugin::class)->prova($this->manifesto($nome));
        } finally {
            unset($_SERVER['APP_ROUTES_CACHE'], $_ENV['APP_ROUTES_CACHE']);
            if ($prima !== null) {
                $_SERVER['APP_ROUTES_CACHE'] = $_ENV['APP_ROUTES_CACHE'] = $prima;
            }
        }
    }

    public function test_fuori_versione_o_con_i_plugin_spenti_dal_file_env_non_si_prova_nemmeno(): void
    {
        $this->mock(ProvaPlugin::class)->shouldNotReceive('prova');
        $nome = $this->plugin(['gestionale_da' => '0.18.0', 'gestionale_fino' => '0.18']);

        $this->artisan('plugin:accendi', ['nome' => $nome])->assertFailed()->expectsOutputToContain('dalla 0.18.0 alla 0.18');
        $this->artisan('plugin:accendi', ['nome' => 'non-ce'])->assertFailed()->expectsOutputToContain('non c\'è «non-ce»');
        config(['plugin.attivi' => false]);
        $this->artisan('plugin:accendi', ['nome' => $nome])->assertFailed()->expectsOutputToContain('PLUGIN_ATTIVI');
    }

    public function test_due_plugin_possono_avere_una_migration_con_lo_stesso_nome(): void
    {
        $this->finta();
        foreach (['plugin_uno', 'plugin_due'] as $tabella) {
            app(GestionePlugin::class)->accendi($this->plugin(file: ['database/migrations/2026_01_01_000000_create_dati_table.php' => str_replace('TABELLA', $tabella, self::TABELLA)]));
            $this->assertTrue(Schema::hasTable($tabella));
        }
        $this->assertSame(2, DB::table(MigrazioniPlugin::TABELLA)->count());
    }

    public function test_se_le_tabelle_non_si_creano_resta_spento(): void
    {
        $this->finta();
        $nome = $this->plugin(file: ['database/migrations/2026_01_01_000000_create_soci_table.php' => str_replace('TABELLA', 'soci', self::TABELLA)]);

        $this->artisan('plugin:accendi', ['nome' => $nome])->assertFailed()->expectsOutputToContain('Le tabelle del plugin');
        $this->assertSame([], app(StatoPlugin::class)->accesi());
    }

    public function test_spegnerlo_lascia_dati_e_permessi_e_riaccenderlo_li_ritrova(): void
    {
        $this->finta();
        $nome = $this->plugin(['permessi' => ['apri' => ['titolo' => 'Aprire', 'ruoli' => ['segretario']]]], ['database/migrations/2026_01_01_000000_x.php' => str_replace('TABELLA', 'plugin_note', self::TABELLA)]);
        $gestione = app(GestionePlugin::class);
        $gestione->accendi($nome);
        DB::table('plugin_note')->insert(['id' => 7]);
        // Tolto a mano dopo l'installazione: riaccendere non lo rimette
        Role::findByName('segretario')->revokePermissionTo("plugin.{$nome}.apri");

        $this->artisan('plugin:spegni', ['nome' => $nome])->assertSuccessful();
        $this->assertSame([], app(StatoPlugin::class)->accesi());
        $this->artisan('plugin:spegni', ['nome' => $nome])->assertFailed();
        $gestione->accendi($nome);

        $this->assertSame([7], DB::table('plugin_note')->pluck('id')->all());
        $this->assertFalse(Role::findByName('segretario')->hasPermissionTo("plugin.{$nome}.apri"));
    }

    public function test_i_permessi_dei_plugin_sopravvivono_all_allineamento_dei_ruoli(): void
    {
        $this->finta();
        $nome = $this->plugin(['permessi' => ['apri' => ['titolo' => 'Aprire', 'ruoli' => ['segretario']]]]);
        app(GestionePlugin::class)->accendi($nome);
        app(GestionePlugin::class)->spegni($nome);
        Role::findByName('segretario')->givePermissionTo('api.view');

        $this->artisan('app:aggiorna-permessi')->assertSuccessful();

        $segretario = Role::findByName('segretario')->permissions->pluck('name')->sort()->values()->all();
        $attesi = [...RuoliAssociazione::permessi('segretario'), "plugin.{$nome}.apri"];
        sort($attesi);
        $this->assertSame($attesi, $segretario);
        $utente = Utente::factory()->operatore()->create();
        $utente->syncRoles(['segretario']);
        $this->assertTrue($utente->can("plugin.{$nome}.apri"));
    }

    public function test_dopo_un_aggiornamento_la_verifica_riaccende_i_sani_e_ferma_gli_altri(): void
    {
        $sano = $this->acceso($this->plugin());
        $vecchio = $this->acceso($this->plugin(['gestionale_fino' => '0.17']));
        $sparito = $this->acceso($this->plugin());
        File::deleteDirectory($this->cartellaPlugin.'/plugins/'.$sparito);
        config(['update.version' => '0.18.0']);
        $this->finta();
        $this->assertStringContainsString('da verificare', (string) PluginCheck::new()->run()->getNotificationMessage());

        $this->artisan('plugin:verifica')->assertSuccessful()->expectsOutputToContain("«{$sano}» funziona");

        $stato = app(StatoPlugin::class);
        // La cartella sparita può essere una copia a metà: non si carica, ma si aspetta che torni
        $this->assertEquals([$sano => ['versione' => '1.0.0', 'gestionale' => '0.18.0'], $sparito => ['versione' => '1.0.0', 'gestionale' => '0.17.0']], $stato->accesi());
        $this->assertSame('2 fermi', PluginCheck::new()->run()->getShortSummary());
        $this->assertStringContainsString('dalla 0.17.0 alla 0.17', (string) $stato->motivo($vecchio));
        // Niente è cambiato: la seconda volta resta da dire solo la cartella che manca
        $this->assertSame([$sparito], array_keys(app(GestionePlugin::class)->verifica()));
    }

    public function test_se_il_server_non_permette_la_prova_un_plugin_acceso_aspetta_e_non_si_spegne(): void
    {
        $nome = $this->acceso($this->plugin());
        config(['update.version' => '0.17.1']);
        $this->finta(new ProvaImpossibile('Senza PHP da riga di comando'));

        $this->assertSame([$nome => 'Senza PHP da riga di comando'], app(GestionePlugin::class)->verifica());

        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());
        $this->assertNull(app(StatoPlugin::class)->motivo($nome));
    }

    public function test_il_database_fermo_durante_la_verifica_non_spegne_il_plugin(): void
    {
        $rotta = "<?php\nreturn new class extends \\Illuminate\\Database\\Migrations\\Migration { public function up(): void { throw new \\PDOException('SQLSTATE[HY000] [1040] Too many connections'); } };\n";
        $nome = $this->acceso($this->plugin(file: ['database/migrations/2026_01_01_000000_x.php' => $rotta]));
        config(['update.version' => '0.17.1']);
        $this->finta();

        $this->assertStringContainsString('Too many connections', (string) app(GestionePlugin::class)->verifica()[$nome]);

        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());
    }

    public function test_il_database_fermo_nella_prova_vera_non_e_colpa_del_plugin(): void
    {
        config(['update.version' => $this->versioneVera()]);
        $nome = $this->plugin(['gestionale_da' => '0.1.0', 'gestionale_fino' => '99.0'], ['src/PluginProvider.php' => $this->provider('throw new \PDOException("SQLSTATE[HY000] [1040] Too many connections");')]);

        $this->expectException(ProvaImpossibile::class);
        app(ProvaPlugin::class)->prova($this->manifesto($nome));
    }

    public function test_spento_da_una_persona_durante_la_verifica_resta_spento(): void
    {
        $nome = $this->acceso($this->plugin());
        config(['update.version' => '0.17.1']);
        $this->mock(ProvaPlugin::class)->shouldReceive('prova')->once()->andReturnUsing(fn () => app(GestionePlugin::class)->spegni($nome));

        app(GestionePlugin::class)->verifica();

        $this->assertSame([], app(StatoPlugin::class)->accesi());
        $this->assertNull(app(StatoPlugin::class)->motivo($nome));
    }

    public function test_due_accensioni_o_verifiche_insieme_no(): void
    {
        $this->mock(ProvaPlugin::class)->shouldNotReceive('prova');
        $this->acceso($this->plugin());
        $altro = $this->plugin();
        config(['update.version' => '0.17.1']);

        $preso = LockNominato::tenta('plugin', function () use ($altro): void {
            $this->assertSame([], app(GestionePlugin::class)->verifica());
            $this->artisan('plugin:accendi', ['nome' => $altro])->assertFailed()->expectsOutputToContain('è in corso');
        });

        $this->assertTrue($preso);
    }

    public function test_una_prova_troppo_lunga_si_ferma(): void
    {
        $prova = app(ProvaPlugin::class);
        $nome = $this->plugin();
        config(['plugin.attesa_prova' => 0.01]);
        try {
            $prova->prova($this->manifesto($nome));
            $this->fail('Doveva scadere.');
        } catch (PluginNonValido $e) {
            $this->assertStringContainsString('in tempo', $e->getMessage());
            $this->assertNotInstanceOf(ProvaImpossibile::class, $e);
        }
    }

    public function test_l_elenco_da_terminale_e_il_controllo_di_salute_dicono_come_stanno(): void
    {
        $this->artisan('plugin:elenco')->assertSuccessful()->expectsOutputToContain('Nessun plugin');
        $this->assertSame('0 accesi', PluginCheck::new()->run()->getShortSummary());

        $nome = $this->acceso($this->plugin());
        $this->assertSame('1 accesi', PluginCheck::new()->run()->getShortSummary());
        app(StatoPlugin::class)->spegni($nome, 'Classe mancante');

        $this->artisan('plugin:elenco')->assertSuccessful()->expectsOutputToContain('Classe mancante');
        $this->assertSame('1 fermi', PluginCheck::new()->run()->getShortSummary());
    }

    public function test_la_verifica_periodica_parte_solo_se_un_plugin_e_stato_acceso(): void
    {
        $evento = collect(app(Schedule::class)->events())->sole(fn ($e): bool => str_contains((string) $e->command, 'plugin:verifica'));

        $this->assertFalse($evento->filtersPass($this->app));
        $this->acceso($this->plugin());
        $this->assertTrue($evento->filtersPass($this->app));
    }
}
