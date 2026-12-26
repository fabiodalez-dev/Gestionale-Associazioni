<?php

namespace App\Services\Plugin;

use App\Support\LockNominato;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Accende, spegne e riprova i plugin. */
class GestionePlugin
{
    private const LOCK = 'plugin';

    public function __construct(
        private readonly CatalogoPlugin $catalogo,
        private readonly StatoPlugin $stato,
        private readonly ProvaPlugin $prova,
        private readonly MigrazioniPlugin $migrazioni,
        private readonly PermessiPlugin $permessi,
        private readonly CaricaPlugin $carica,
    ) {}

    /** @throws PluginNonValido se non si può: il plugin resta com'era */
    public function accendi(string $nome): Manifesto
    {
        $plugin = null;
        LockNominato::tenta(self::LOCK, function () use ($nome, &$plugin): void {
            $plugin = $this->provaEAccendi($nome);
        });

        return $plugin ?? throw new ProvaImpossibile('Un\'altra accensione o verifica è in corso: riprova tra un minuto.');
    }

    private function provaEAccendi(string $nome, bool $soloSeAcceso = false): Manifesto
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
            $motivo = 'Le tabelle del plugin non si sono create: '.$e->getMessage();
            throw CaricaPlugin::databaseFermo($e) ? new ProvaImpossibile($motivo, previous: $e) : new PluginNonValido($motivo, previous: $e);
        }
        $this->permessi->crea($plugin);
        if (! $this->stato->accendi($plugin, $gestionale, $soloSeAcceso)) {
            return $plugin; // Spento da una persona mentre lo si provava: resta spento
        }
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
        // Dopo un aggiornamento può partire anche dal cron nello stesso momento: ne lavora una sola
        LockNominato::tenta(self::LOCK, function () use (&$esiti): void {
            $esiti = $this->riprova();
        });

        return $esiti;
    }

    /** @return array<string, ?string> */
    private function riprova(): array
    {
        $esiti = [];
        foreach ($this->catalogo->elenco() as $nome => $plugin) {
            if (! $plugin['acceso'] || $plugin['stato'] === 'acceso') {
                continue;
            }
            if ($plugin['manifesto'] === null) {
                // Cartella sparita o a metà di una copia: non si carica, e quando torna si riprova
                $esiti[$nome] = $plugin['motivo'];

                continue;
            }
            try {
                $this->provaEAccendi($nome, soloSeAcceso: true);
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
