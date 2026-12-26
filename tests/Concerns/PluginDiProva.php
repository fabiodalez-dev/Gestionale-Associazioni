<?php

namespace Tests\Concerns;

use App\Models\Utente;
use App\Services\Plugin\CaricaPlugin;
use App\Services\Plugin\Manifesto;
use App\Services\Plugin\StatoPlugin;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** Plugin finti in una cartella temporanea: quella vera e il suo file di stato non si toccano mai. */
trait PluginDiProva
{
    protected string $cartellaPlugin;

    protected function preparaPlugin(): void
    {
        $this->cartellaPlugin = sys_get_temp_dir().'/plugin_prova_'.uniqid();
        File::ensureDirectoryExists($this->cartellaPlugin.'/plugins');
        config(['plugin.attivi' => true, 'plugin.percorso' => $this->cartellaPlugin.'/plugins', 'plugin.stato' => $this->cartellaPlugin.'/plugin.json', 'update.version' => '0.17.0']);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->cartellaPlugin));
    }

    /**
     * Un nome nuovo ogni volta: le classi PHP restano in memoria per tutto il processo.
     *
     * @param  array<string, mixed>  $manifesto
     * @param  array<string, string>  $file  percorso => contenuto; {spazio} e {nome} si sostituiscono
     */
    protected function plugin(array $manifesto = [], array $file = [], ?string $nome = null): string
    {
        $nome ??= 'prova-'.Str::lower(Str::random(3)).'a'.random_int(100, 999);
        $file += ['src/PluginProvider.php' => $this->provider()];
        $file['plugin.json'] ??= (string) json_encode($manifesto + [
            'nome' => $nome, 'titolo' => 'Plugin di prova', 'versione' => '1.0.0', 'gestionale_da' => '0.17.0', 'gestionale_fino' => '0.18',
        ]);
        foreach ($file as $percorso => $contenuto) {
            $qui = $this->cartellaPlugin.'/plugins/'.$nome.'/'.$percorso;
            File::ensureDirectoryExists(dirname($qui));
            File::put($qui, strtr($contenuto, ['{spazio}' => 'Plugin\\'.Str::studly($nome), '{nome}' => $nome]));
        }

        return $nome;
    }

    protected function provider(string $avvio = ''): string
    {
        return "<?php\nnamespace {spazio};\nclass PluginProvider extends \\Illuminate\\Support\\ServiceProvider\n{\n    public function boot(): void\n    {\n        {$avvio}\n    }\n}\n";
    }

    /** Acceso senza passare dalla prova di avvio. */
    protected function acceso(string $nome): string
    {
        app(StatoPlugin::class)->accendi($this->manifesto($nome), '0.17.0');

        return $nome;
    }

    protected function manifesto(string $nome): Manifesto
    {
        return Manifesto::leggi($this->cartellaPlugin.'/plugins/'.$nome);
    }

    /** @param  array<string, mixed>  $dati */
    protected function amministratore(array $dati = []): Utente
    {
        return tap(Utente::factory()->adminAssociazione()->create($dati), fn (Utente $u) => $u->assignRole('admin_associazione'));
    }

    /** Come all'avvio di una richiesta nuova. */
    protected function carica(): CaricaPlugin
    {
        $this->app->forgetInstance(CaricaPlugin::class);
        app(CaricaPlugin::class)->carica();

        return app(CaricaPlugin::class);
    }
}
