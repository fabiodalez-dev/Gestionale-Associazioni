<?php

namespace App\Http\Middleware;

use App\Services\Installer\InstallerService;
use App\Services\Sistema\CronDiRiserva;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guardia dell'installer:
 * - app NON installata → tutte le rotte web reindirizzano a /install
 *   (il .env mancante viene creato da .env.example e l'APP_KEY generata al
 *   volo, così il wizard funziona anche senza accesso al terminale);
 * - app installata → /install* non è più raggiungibile.
 *
 * Registrato in PREPEND al gruppo web: deve agire prima di EncryptCookies.
 */
class EnsureInstalled
{
    public function handle(Request $request, Closure $next): Response
    {
        $rottaInstaller = $request->is('install', 'install/*');

        if (! config('installer.enabled')) {
            // Installer disattivato via env: il wizard non esiste, qualunque
            // sia lo stato del lock (il flag chiude, non apre)
            abort_if($rottaInstaller, 404);

            return $next($request);
        }

        if (app()->environment('testing') && ! config('installer.enforce_in_tests')) {
            abort_if($rottaInstaller && file_exists((string) config('installer.lock_file')), 404);

            return $next($request);
        }

        $installed = file_exists(config('installer.lock_file'));

        if ($installed) {
            if ($rottaInstaller) {
                return redirect('/login');
            }

            // Senza cron, le attività programmate partono dal web, dopo la risposta (#68)
            app(CronDiRiserva::class)->pianifica($request);

            return $next($request);
        }

        // Non installata: crea il .env se manca e garantisce l'APP_KEY prima
        // che EncryptCookies la richieda (primo avvio senza terminale)
        $installer = app(InstallerService::class);
        if ($installer->preparaEnv()) {
            // .env appena creato: questa richiesta è partita senza (sessione,
            // cache e database con i valori predefiniti del framework), si
            // ricomincia con la configurazione giusta
            return redirect($request->fullUrl());
        }

        if ($request->is('up')) {
            return $next($request);
        }
        $token = $request->cookies->get((string) config('installer.in_progress_cookie'));
        $token = is_string($token) ? $token : null;

        if ($installer->adminExists()) {
            // Lock assente ma super admin presente (installazione manuale via
            // CLI, lock perso in un deploy, o un wizard interrotto tra la
            // creazione dell'admin e la scrittura del lock): scrive il lock e
            // chiude il wizard, che altrimenti resterebbe aperto senza login.
            // Nessuna eccezione per il browser che installava: lo step admin
            // chiude l'installazione nella stessa richiesta
            $installer->markInstalled();

            return $rottaInstaller ? redirect('/login') : $next($request);
        }

        if ($rottaInstaller) {
            // La diagnosi (sola lettura) resta aperta a chiunque finché l'app
            // non è installata: serve proprio quando il wizard è bloccato
            if ($request->is('install/diagnosi')) {
                return $next($request);
            }

            // Schema installato da un wizard in corso (marcatore presente) ma
            // super admin non ancora creato: gli step successivi restano al
            // browser che ha il token, altrimenti chiunque potrebbe creare
            // l'amministratore o rifare il database nel frattempo. Si finisce
            // nella diagnosi, che spiega il blocco e come uscirne
            if (! $request->is('install') && $installer->wizardRivendicato() && $installer->databaseReady() && ! $installer->wizardInCorso($token)) {
                // (la sessione qui non è ancora partita: il motivo va
                // nell'URL, la diagnosi lo traduce in un testo fisso)
                return redirect()->route('installer.diagnosi', ['motivo' => 'altro-browser']);
            }

            return $next($request);
        }

        return redirect('/install');
    }
}
