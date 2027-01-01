<?php

use App\Http\Middleware\AllineaSchemaDopoAggiornamento;
use App\Http\Middleware\BloccaPasswordLocale;
use App\Http\Middleware\EnsureCorsiAttivi;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureModalitaAsd;
use App\Http\Middleware\EnsureStaff2fa;
use App\Http\Middleware\EnsureSuperAdmin2fa;
use App\Http\Middleware\EnsureTenantSelected;
use App\Http\Middleware\EnsureUtenteAttivo;
use App\Http\Middleware\RobotsNoIndex;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SessioneInUso;
use App\Http\Middleware\SpegniRicordami;
use App\Services\Plugin\CaricaPlugin;
use App\Support\SessioneScaduta;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Csp\AddCspHeaders;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => require __DIR__.'/../routes/salute.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Quali proxy sono attendibili lo dice config/trustedproxy.php; da loro
        // si accettano solo IP e protocollo, non l'host: con X-Forwarded-Host
        // un visitatore potrebbe cambiare l'indirizzo scritto nei link
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->alias([
            'tenant' => EnsureTenantSelected::class,
            // Pagine della modalità ASD/SSD (issue #83): 404 se l'associazione non l'ha attivata
            'asd' => EnsureModalitaAsd::class,
            'corsi' => EnsureCorsiAttivi::class,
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
            // «Ricordami» spento dalle impostazioni: via i cookie prima che qualcuno li legga
            SpegniRicordami::class,
            // Quando la sessione è stata rinnovata, per le pagine aperte in altre schede
            SessioneInUso::class,
        ]);

        // Il token del wizard viene letto da EnsureInstalled, che gira prima
        // della decifratura dei cookie: resta in chiaro (è già un segreto
        // casuale, nel file c'è solo il suo hash)
        $middleware->encryptCookies(except: ['installer_token']);

        // Security headers + Content-Security-Policy su tutte le risposte web (miglioramento 5)
        // + revoca immediata per gli utenti staff disattivati o con la password
        //   cambiata altrove (gira dopo StartSession del gruppo web)
        $middleware->web(append: [
            // Primo caricamento dopo un cambio di versione: aggiunge tabelle
            // e colonne mancanti rispetto a schema.sql (dopo EnsureInstalled,
            // solo ad app installata)
            AllineaSchemaDopoAggiornamento::class,
            EnsureUtenteAttivo::class,
            // «Solo SSO»: niente password locali per il pannello
            BloccaPasswordLocale::class,
            // 2FA obbligatoria per il super admin (SUPER_ADMIN_2FA_OBBLIGATORIA)
            EnsureSuperAdmin2fa::class,
            // 2FA chiesta dall'associazione al suo staff (Ruoli e permessi)
            EnsureStaff2fa::class,
            SecurityHeaders::class,
            AddCspHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Firma dei moduli pubblici (modalità ASD/SSD): un data URL fino a
        // 700 KB non va nella sessione con l'input da riproporre
        $exceptions->dontFlash(SessioneScaduta::MAI_RIPROPOSTI);

        // Sessione finita con la pagina aperta: si torna al login o al modulo, con una spiegazione
        $exceptions->render(fn (HttpException $e, Request $request) => $e->getStatusCode() === 419 ? SessioneScaduta::risposta($request) : null);
        $exceptions->render(function (AuthenticationException $e, Request $request): void {
            SessioneScaduta::segna($request);
        });

        // Un plugin che rompe una pagina del gestionale si spegne
        $exceptions->report(fn (Throwable $e) => app(CaricaPlugin::class)->eccezione($e));

        // Nel pannello solo gli errori di validazione, e solo a chi chiede
        // JSON: gli altri restano pagine e reindirizzamenti
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => $request->is('api/*') || ($e instanceof ValidationException && $request->wantsJson()),
        );
    })->create();
