<?php

use App\Http\Middleware\AllineaSchemaDopoAggiornamento;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureSuperAdmin2fa;
use App\Http\Middleware\EnsureTenantSelected;
use App\Http\Middleware\EnsureUtenteAttivo;
use App\Http\Middleware\RichiedeModalitaSportiva;
use App\Http\Middleware\RobotsNoIndex;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Csp\AddCspHeaders;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant' => EnsureTenantSelected::class,
            // Moduli sportivi solo per ASD e SSD (#116), dopo 'tenant'
            'modalita.sportiva' => RichiedeModalitaSportiva::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        // Guardia installer PRIMA di EncryptCookies (genera APP_KEY se manca)
        // X-Robots-Tag noindex su tutto tranne le pagine pubbliche del mini-sito
        // (#45): in testa al gruppo, così copre anche i redirect al login, i 404
        // del binding e le firme non valide dei middleware successivi. Non copre
        // gli URL che non corrispondono a nessuna rotta: il 404 del router nasce
        // prima del gruppo web, ma per i motori basta lo status
        $middleware->web(prepend: [
            RobotsNoIndex::class,
            EnsureInstalled::class,
        ]);

        // Il token del wizard viene letto da EnsureInstalled, che gira prima
        // della decifratura dei cookie: resta in chiaro (è già un segreto
        // casuale, nel file c'è solo il suo hash)
        $middleware->encryptCookies(except: ['installer_token']);

        // Security headers + Content-Security-Policy su tutte le risposte web (miglioramento 5)
        // + revoca immediata per gli utenti staff disattivati (gira dopo
        //   StartSession/AuthenticateSession del gruppo web)
        $middleware->web(append: [
            // Primo caricamento dopo un cambio di versione: aggiunge tabelle
            // e colonne mancanti rispetto a schema.sql (dopo EnsureInstalled,
            // solo ad app installata)
            AllineaSchemaDopoAggiornamento::class,
            EnsureUtenteAttivo::class,
            // 2FA obbligatoria per il super admin (SUPER_ADMIN_2FA_OBBLIGATORIA)
            EnsureSuperAdmin2fa::class,
            SecurityHeaders::class,
            AddCspHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Firma del modulo di iscrizione (issue #104): data URL di centinaia
        // di KB, da non rimettere in sessione con old() dopo un errore
        $exceptions->dontFlash(['firma']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
