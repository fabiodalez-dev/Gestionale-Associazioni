<?php

namespace App\Services\Plugin;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Quali plugin sono accesi, in storage/app/plugin.json. Per ognuno la sua
 * versione e quella del gestionale con cui si è provato: se una delle due
 * cambia, il plugin non si carica finché non si riprova.
 */
class StatoPlugin
{
    /** @return array<string, array{versione: string, gestionale: string}> */
    public function accesi(): array
    {
        return array_filter($this->leggi()['accesi'], fn (mixed $p, int|string $nome): bool => Manifesto::nomeValido((string) $nome)
            && is_array($p) && is_string($p['versione'] ?? null) && is_string($p['gestionale'] ?? null), ARRAY_FILTER_USE_BOTH);
    }

    /** Perché il gestionale ne ha spento uno da solo; null se non è successo. */
    public function motivo(string $nome): ?string
    {
        $motivo = $this->leggi()['spenti'][$nome]['motivo'] ?? null;

        return is_string($motivo) ? $motivo : null;
    }

    /** @return bool falso se, con $soloSeAcceso, nel frattempo qualcuno l'ha spento */
    public function accendi(Manifesto $plugin, string $gestionale, bool $soloSeAcceso = false): bool
    {
        $acceso = true;
        $this->cambia(function (array $stato) use ($plugin, $gestionale, $soloSeAcceso, &$acceso): array {
            if ($soloSeAcceso && ! isset($stato['accesi'][$plugin->nome])) {
                $acceso = false;

                return $stato;
            }
            $stato['accesi'][$plugin->nome] = ['versione' => $plugin->versione, 'gestionale' => $gestionale];
            unset($stato['spenti'][$plugin->nome]);

            return $stato;
        });

        return $acceso;
    }

    /** Con un motivo l'ha fermato il gestionale; senza, l'ha spento una persona. */
    public function spegni(string $nome, ?string $motivo = null): void
    {
        $this->cambia(function (array $stato) use ($nome, $motivo): array {
            unset($stato['accesi'][$nome], $stato['spenti'][$nome]);
            if ($motivo !== null) {
                $stato['spenti'][$nome] = ['motivo' => mb_substr($motivo, 0, 1000), 'il' => date('c')];
            }

            return $stato;
        });
    }

    private function file(): string
    {
        return (string) config('plugin.stato');
    }

    /** @return array{accesi: array<mixed>, spenti: array<mixed>} */
    private function leggi(): array
    {
        $dati = is_file($this->file()) ? json_decode((string) @file_get_contents($this->file()), true) : null;

        // Illeggibile vuol dire tutti spenti: mai un plugin caricato per sbaglio
        return [
            'accesi' => is_array($dati['accesi'] ?? null) ? $dati['accesi'] : [],
            'spenti' => is_array($dati['spenti'] ?? null) ? $dati['spenti'] : [],
        ];
    }

    /** @param  callable(array{accesi: array<mixed>, spenti: array<mixed>}): array<string, mixed>  $come */
    private function cambia(callable $come): void
    {
        File::ensureDirectoryExists(dirname($this->file()));
        // Creato da un altro utente (terminale o cron) può essere di sola lettura: per il blocco basta
        $lock = @fopen($this->file().'.lock', 'c') ?: (is_file($this->file().'.lock') ? @fopen($this->file().'.lock', 'r') : false);
        $negato = 'Non riesco a scrivere '.$this->file().': controlla i permessi della cartella.';
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new PluginNonValido($negato);
        }
        try {
            $nuovo = (string) json_encode($come($this->leggi()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            try {
                // Sostituzione in un colpo solo: chi legge non trova mai un file a metà
                File::replace($this->file(), $nuovo, 0664);
            } catch (Throwable $e) {
                throw new PluginNonValido($negato, previous: $e);
            }
        } finally {
            fclose($lock);
        }
    }
}
