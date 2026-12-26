<?php

namespace App\Console\Commands;

use App\Plugin\Agganci;
use App\Services\Plugin\CaricaPlugin;
use App\Services\Plugin\MigrazioniPlugin;
use App\Services\Plugin\PluginNonValido;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Routing\Route as Rotta;
use Illuminate\Support\Facades\File;

/**
 * Lo lancia ProvaPlugin in un processo separato, con il plugin già caricato:
 * qui si aprono tutti i suoi file, anche quelli che servono solo in una pagina.
 */
class PluginProva extends Command
{
    protected $signature = 'plugin:prova {nome} {parola}';

    protected $description = 'Prova di avvio di un plugin (uso interno: per accenderlo c\'è plugin:accendi)';

    protected $hidden = true;

    public function handle(CaricaPlugin $carica, MigrazioniPlugin $migrazioni): int
    {
        try {
            $this->controlla((string) $this->argument('nome'), $carica, $migrazioni);
        } catch (PluginNonValido $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line((string) $this->argument('parola'));

        return self::SUCCESS;
    }

    private function controlla(string $nome, CaricaPlugin $carica, MigrazioniPlugin $migrazioni): void
    {
        $plugin = $carica->caricati()[$nome] ?? throw new PluginNonValido("«{$nome}» non si è caricato.");

        foreach (File::allFiles($plugin->cartella.'/src') as $file) {
            if ($file->getExtension() === 'php') {
                $classe = $plugin->spazio().str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
                if (! class_exists($classe) && ! interface_exists($classe) && ! trait_exists($classe) && ! enum_exists($classe)) {
                    throw new PluginNonValido("In src/{$file->getRelativePathname()} manca {$classe}.");
                }
            }
        }
        foreach (glob($migrazioni->cartella($plugin).'/*.php') ?: [] as $file) {
            if (! (require $file) instanceof Migration) {
                throw new PluginNonValido('La migration '.basename($file).' deve finire con «return new class extends Migration».');
            }
        }
<<<<<<< HEAD
        $this->rotteProtette($nome);
        if (($errori = app(Agganci::class)->errori()) !== []) {
            throw new PluginNonValido(implode(' ', $errori));
        }
=======
        $this->rotteProtette($carica->rotteDellaProva());
>>>>>>> feat/plugin-pagina
    }

    /**
     * Ogni pagina dice chi la può aprire, ovunque sia registrata: senza, la vedrebbe tutto lo staff o chiunque.
     *
     * @param  list<Rotta>  $rotte
     */
    private function rotteProtette(array $rotte): void
    {
        if ($this->laravel->routesAreCached()) {
            throw new PluginNonValido('Le rotte sono in cache: le pagine del plugin non si possono controllare.');
        }
        foreach ($rotte as $rotta) {
            if (preg_grep('/^(can|permission|Illuminate\\\\Auth\\\\Middleware\\\\Authorize):/', array_filter($rotta->gatherMiddleware(), is_string(...))) === []) {
                throw new PluginNonValido("La pagina {$rotta->uri()} non dice chi la può aprire: aggiungi ->middleware('can:…').");
            }
        }
    }
}
