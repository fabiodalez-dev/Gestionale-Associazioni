<?php

namespace App\Services\Plugin;

use App\Services\Update\BinarioPhpCli;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Avvia il gestionale con il plugin dentro, in un processo separato: un
 * metodo non più compatibile con la classe che estende è un errore fatale, e
 * qui ferma solo la prova.
 */
class ProvaPlugin
{
    /** @throws PluginNonValido */
    public function prova(Manifesto $plugin): void
    {
        $binario = BinarioPhpCli::daConfig();
        $php = $binario->trova();
        if ($php === null) {
            throw new ProvaImpossibile('Per provare il plugin serve PHP da riga di comando ('.$binario->errore().'): imposta UPDATE_PHP_BINARY nel file .env.');
        }

        // La parola la dice solo il comando arrivato in fondo: un plugin che esce prima non passa
        $parola = Str::random(20);
        try {
            $processo = new Process([$php, base_path('artisan'), 'plugin:prova', $plugin->nome, $parola, '--no-ansi'], base_path(), [
                CaricaPlugin::VARIABILE_PROVA => $plugin->nome,
                'PLUGIN_ATTIVI' => 'true',
                // Senza terminale l'errore andrebbe a capo a 80 colonne, in mezzo alle parole
                'COLUMNS' => '1000',
                'PLUGIN_PERCORSO' => (string) config('plugin.percorso'),
                'PLUGIN_STATO' => (string) config('plugin.stato'),
                // Senza le cache: con le rotte in cache le pagine del plugin non si caricherebbero e nessuno le controllerebbe
                'APP_ROUTES_CACHE' => $senza = storage_path('framework/senza-cache-'.Str::random(40).'.php'),
                'APP_CONFIG_CACHE' => $senza,
                'APP_EVENTS_CACHE' => $senza,
            ], null, (float) config('plugin.attesa_prova'));
            $processo->run();
        } catch (ProcessTimedOutException) {
            throw new PluginNonValido('La prova di avvio non è finita in tempo.');
        } catch (Throwable $e) {
            throw new ProvaImpossibile('Questo server non permette la prova di avvio: '.$e->getMessage());
        }

        if (! $processo->isSuccessful() || ! str_contains($processo->getOutput(), $parola)) {
            $detto = trim((string) preg_replace('/\s+/', ' ', $processo->getErrorOutput().' '.$processo->getOutput()));
            $motivo = 'La prova di avvio non è riuscita: '.Str::limit($detto !== '' ? $detto : 'il plugin ha chiuso il programma', 600);
            // Senza SQLSTATE non è il database: «No such file or directory» lo dice anche un require sbagliato
            throw str_contains($detto, 'SQLSTATE') && CaricaPlugin::databaseFermo(new PDOException($detto)) ? new ProvaImpossibile($motivo) : new PluginNonValido($motivo);
        }
    }
}
