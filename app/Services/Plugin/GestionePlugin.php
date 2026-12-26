<?php

namespace App\Services\Plugin;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Accende, spegne e riprova i plugin. */
class GestionePlugin
{
    public function __construct(
        private readonly CatalogoPlugin $catalogo,
        private readonly StatoPlugin $stato,
        private readonly ProvaPlugin $prova,
        private readonly MigrazioniPlugin $migrazioni,
        private readonly PermessiPlugin $permessi,
        private readonly CaricaPlugin $carica,
    ) {}

    /** @throws PluginNonValido se non si può: il plugin resta spento */
    public function accendi(string $nome): Manifesto
    {
        if (! config('plugin.attivi')) {
            throw new ProvaImpossibile('I plugin sono tutti spenti da PLUGIN_ATTIVI nel file .env.');
        }
        $plugin = $this->catalogo->trova($nome);
        $gestionale = $this->catalogo->versioneGestionale();
        if (! $plugin->compatibile($gestionale)) {
            throw new PluginNonValido("Il plugin è per il gestionale dalla {$plugin->da} alla {$plugin->fino}, qui c'è la {$gestionale}.");
        }
        $this->prova->prova($plugin);
        try {
            $this->migrazioni->esegui($plugin);
        } catch (Throwable $e) {
            throw new PluginNonValido('Le tabelle del plugin non si sono create: '.$e->getMessage(), previous: $e);
        }
        $this->permessi->crea($plugin);
        $this->stato->accendi($plugin, $gestionale);
        $this->riparti();
        Log::info("Plugin «{$nome}» {$plugin->versione} acceso", ['utente' => auth()->id()]);

        return $plugin;
    }

    /** Tabelle, dati e permessi restano: riaccendendolo si ritrova tutto. */
    public function spegni(string $nome): void
    {
        $this->stato->spegni($nome);
        $this->riparti();
        Log::info("Plugin «{$nome}» spento", ['utente' => auth()->id()]);
    }

    /**
     * Riprova quelli accesi il cui codice, o quello del gestionale, è
     * cambiato. Chi non passa resta spento, con il motivo.
     *
     * @return array<string, ?string> nome => perché non è ripartito, null se è a posto
     */
    public function verifica(): array
    {
        $esiti = [];
        foreach ($this->catalogo->elenco() as $nome => $plugin) {
            if ($plugin['stato'] !== 'da verificare' && ! ($plugin['stato'] === 'non valido' && isset($this->stato->accesi()[$nome]))) {
                continue;
            }
            try {
                $this->accendi($nome);
                $esiti[$nome] = null;
            } catch (ProvaImpossibile $e) {
                // Resta fermo ma non spento: riparte appena la prova si può fare
                $esiti[$nome] = $e->getMessage();
            } catch (PluginNonValido $e) {
                $this->stato->spegni($nome, $e->getMessage());
                $this->riparti();
                Log::warning("Plugin «{$nome}» spento: non ha passato la verifica", ['errore' => $e->getMessage()]);
                $esiti[$nome] = $e->getMessage();
            }
        }

        return $esiti;
    }

    /** Cache e processi della coda hanno in memoria i plugin di prima. */
    private function riparti(): void
    {
        $this->carica->svuotaCache();
        Artisan::call('queue:restart');
    }
}
