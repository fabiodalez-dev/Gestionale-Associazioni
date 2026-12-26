<?php

namespace Tests\Feature\Plugin;

use App\Services\Plugin\CaricaPlugin;
use App\Services\Plugin\StatoPlugin;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;
use Throwable;

/** Quali plugin si caricano, che cosa aggiungono e come si fermano quelli rotti (#206). */
class CaricaPluginTest extends TestCase
{
    use PluginDiProva;
    use RefreshDatabase;

    private const PAGINA = "<?php\nuse Illuminate\\Support\\Facades\\Route;\nRoute::view('/', '{nome}::pagina')->middleware('can:soci.view')->name('index');\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
        (new RolesSeeder)->run();
    }

    private function conPagina(): string
    {
        return $this->plugin(file: ['routes/pannello.php' => self::PAGINA, 'resources/views/pagina.blade.php' => 'Pagina del plugin']);
    }

    public function test_un_plugin_acceso_aggiunge_la_sua_pagina_protetta(): void
    {
        $nome = $this->acceso($this->conPagina());
        $this->assertSame([$nome], array_keys($this->carica()->caricati()));

        $url = route("plugin.{$nome}.index");
        $this->assertStringEndsWith("/plugin/{$nome}", $url);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->amministratore())->get($url)->assertOk()->assertSee('Pagina del plugin');
    }

    public function test_spento_o_con_plugin_attivi_falso_o_in_manutenzione_non_si_carica(): void
    {
        $nome = $this->conPagina();
        $this->assertSame([], $this->carica()->caricati());

        $this->acceso($nome);
        config(['plugin.attivi' => false]);
        $this->assertSame([], $this->carica()->caricati());
        config(['plugin.attivi' => true]);

        // Il file vero della manutenzione è di chi usa questa macchina: qui un'altra cartella
        $storage = $this->app->storagePath();
        $this->app->useStoragePath($this->cartellaPlugin.'/storage');
        File::ensureDirectoryExists(storage_path('framework'));
        File::put(storage_path('framework/down'), '{}');
        try {
            $this->assertSame([], $this->carica()->caricati());
        } finally {
            $this->app->useStoragePath($storage);
        }

        $this->assertFalse(Route::has("plugin.{$nome}.index"));
        $this->assertSame([$nome], array_keys($this->carica()->caricati()));
    }

    public function test_dopo_un_cambio_di_versione_aspetta_la_verifica_senza_spegnersi(): void
    {
        $nome = $this->acceso($this->plugin());

        config(['update.version' => '0.17.1']);
        $this->assertSame([], $this->carica()->caricati());

        config(['update.version' => '0.17.0']);
        File::put($this->cartellaPlugin."/plugins/{$nome}/plugin.json", str_replace('1.0.0', '1.1.0', File::get($this->cartellaPlugin."/plugins/{$nome}/plugin.json")));
        $this->assertSame([], $this->carica()->caricati());

        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());
    }

    public function test_un_errore_all_avvio_spegne_solo_quel_plugin(): void
    {
        $rotti = [
            'errore' => $this->plugin(file: ['src/PluginProvider.php' => $this->provider("throw new \\RuntimeException('Mi sono rotto');")]),
            'senza classe' => $this->plugin(file: ['src/PluginProvider.php' => '<?php']),
            'rotte' => $this->plugin(file: ['routes/pannello.php' => '<?php funzioneCheNonEsiste();']),
        ];
        array_map($this->acceso(...), $rotti);
        $sano = $this->acceso($this->plugin(nome: 'zzz-sano-'.random_int(1000, 9999)));

        $this->assertSame([$sano], array_keys($this->carica()->caricati()));

        $stato = app(StatoPlugin::class);
        $this->assertSame([$sano], array_keys($stato->accesi()));
        $this->assertSame('Mi sono rotto', $stato->motivo($rotti['errore']));
        $this->assertStringContainsString('PluginProvider', (string) $stato->motivo($rotti['senza classe']));
        $this->assertStringContainsString('funzioneCheNonEsiste', (string) $stato->motivo($rotti['rotte']));
    }

    #[TestWith(['[2002] Connection refused'])]
    #[TestWith(['[1040] Too many connections'])]
    public function test_se_all_avvio_il_database_non_risponde_il_plugin_resta_acceso(string $errore): void
    {
        $nome = $this->acceso($this->plugin(file: ['src/PluginProvider.php' => $this->provider("throw new \\PDOException('SQLSTATE[HY000] {$errore}');")]));

        $this->assertSame([], $this->carica()->caricati());

        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());
        $this->assertNull(app(StatoPlugin::class)->motivo($nome));
    }

    public function test_un_errore_in_una_pagina_del_gestionale_spegne_il_plugin_nella_sua_no(): void
    {
        $rompi = '\Illuminate\Support\Facades\Event::listen("rompi", function () { throw new \RuntimeException("Ascoltatore rotto"); });';
        $nome = $this->acceso($this->plugin(file: ['src/PluginProvider.php' => $this->provider($rompi)]));
        $carica = $this->carica();
        (new ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false);
        try {
            event('rompi');
            $this->fail('Doveva fallire.');
        } catch (RuntimeException $e) {
        }

        $this->app->instance('request', Request::create("/plugin/{$nome}/visite"));
        $carica->eccezione($e);
        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());

        $this->app->instance('request', Request::create('/soci'));
        $carica->eccezione(new RuntimeException('Un errore del gestionale'));
        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());

        // Anche dentro un'altra eccezione, come fanno le viste
        report(new RuntimeException('Pagina non riuscita', previous: $e));
        $this->assertSame('Ascoltatore rotto', app(StatoPlugin::class)->motivo($nome));
    }

    public function test_un_errore_in_una_vista_del_plugin_lo_spegne_e_in_una_del_gestionale_no(): void
    {
        config(['view.compiled' => $viste = $this->cartellaPlugin.'/viste']);
        File::ensureDirectoryExists($viste);
        $this->app->forgetInstance('blade.compiler');
        $this->app->forgetInstance('view.engine.resolver');
        $this->app->forgetInstance('view');
        View::clearResolvedInstance('view');
        $riquadro = '\Illuminate\Support\Facades\View::composer("auth.login", fn () => view("{nome}::riquadro")->render());';
        $nome = $this->acceso($this->plugin(file: ['src/PluginProvider.php' => $this->provider($riquadro), 'resources/views/riquadro.blade.php' => '{{ $nonEsiste->nome }}']));
        $this->carica();
        File::put($this->cartellaPlugin.'/gestionale.blade.php', '{{ $nonEsiste->nome }}');
        (new ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false);

        try {
            View::file($this->cartellaPlugin.'/gestionale.blade.php')->render();
            $this->fail('Doveva fallire.');
        } catch (Throwable $e) {
            app(CaricaPlugin::class)->eccezione($e);
        }
        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());

        $this->get(route('login'))->assertServerError();

        $this->assertStringContainsString('nonEsiste', (string) app(StatoPlugin::class)->motivo($nome));
    }

    public function test_mentre_si_sostituisce_la_cartella_il_plugin_non_si_carica_e_resta_acceso(): void
    {
        $nome = $this->acceso($this->plugin());
        $file = $this->cartellaPlugin."/plugins/{$nome}/plugin.json";
        $intero = File::get($file);

        File::put($file, substr($intero, 0, 20));
        $this->assertSame([], $this->carica()->caricati());
        File::delete($file);
        $this->assertSame([], $this->carica()->caricati());
        $this->assertArrayHasKey($nome, app(StatoPlugin::class)->accesi());

        File::put($file, $intero);
        $this->assertSame([$nome], array_keys($this->carica()->caricati()));
    }

    public function test_un_errore_fatale_spegne_il_plugin_da_cui_viene(): void
    {
        $nome = $this->acceso($this->plugin());
        $carica = $this->carica();
        $stato = app(StatoPlugin::class);
        $file = $this->cartellaPlugin."/plugins/{$nome}/src/Altra.php";

        $carica->erroreFatale(null);
        $carica->erroreFatale(['type' => E_WARNING, 'message' => 'Avviso', 'file' => $file]);
        $carica->erroreFatale(['type' => E_ERROR, 'message' => 'Del gestionale', 'file' => app_path('Models/Socio.php')]);
        // Troppi dati in una sua pagina: si ferma solo quella
        $this->app->instance('request', Request::create("/plugin/{$nome}"));
        $carica->erroreFatale(['type' => E_ERROR, 'message' => 'Allowed memory size of 128 bytes exhausted', 'file' => $file]);
        $this->assertArrayHasKey($nome, $stato->accesi());

        $carica->erroreFatale(['type' => E_COMPILE_ERROR, 'message' => 'Declaration must be compatible', 'file' => $file]);
        $this->assertSame('Declaration must be compatible', $stato->motivo($nome));
    }

    public function test_quando_si_ferma_un_plugin_le_cache_con_dentro_le_sue_rotte_spariscono(): void
    {
        $this->app->useBootstrapPath($this->cartellaPlugin.'/bootstrap');
        File::ensureDirectoryExists($this->cartellaPlugin.'/bootstrap/cache');
        $cache = array_map(fn (string $f): string => $this->cartellaPlugin.'/bootstrap/cache/'.$f, ['config.php', 'routes-v7.php', 'events.php']);

        app(CaricaPlugin::class)->svuotaCache();
        foreach ([$this->app->getCachedConfigPath(), $this->app->getCachedRoutesPath(), $this->app->getCachedEventsPath()] as $i => $percorso) {
            $this->assertSame($cache[$i], $percorso);
            File::put($percorso, '<?php return [];');
        }
        app(CaricaPlugin::class)->svuotaCache();

        array_map($this->assertFileDoesNotExist(...), $cache);
    }
}
