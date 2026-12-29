<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\SessionManager;

/**
 * Esegue un lavoro di sistema dentro una richiesta web come se girasse dal
 * cron: nessun utente autenticato, sessione vuota, nessun tenant pubblico.
 *
 * Lo scope globale di BelongsToAssociazione legge proprio questi tre dati:
 * senza toglierli, un comando pianificato fatto partire dalla visita di un
 * utente staff (o da una pagina /a/{slug}) vedrebbe solo il tenant del
 * visitatore, e l'hook creating darebbe ai record il suo associazione_id.
 *
 * Niente logout: farebbe partire l'evento Logout (registro degli accessi) e
 * toccherebbe la sessione vera. Le guardie vengono ricreate su una sessione
 * in memoria e su una richiesta vuota (senza il cookie "ricordami"), poi
 * tutto torna com'era.
 */
final class ContestoDiSistema
{
    private static int $aperti = 0;

    public static function attivo(): bool
    {
        return self::$aperti > 0;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $lavoro
     * @return T
     */
    public static function esegui(Closure $lavoro): mixed
    {
        $app = app();
        $auth = $app['auth'];

        $sessioneManager = $app->bound('session') ? $app->make('session') : null;
        $sessioneStore = $app->resolved('session.store') ? $app->make('session.store') : null;
        $tenantPubblico = $app->bound('tenant.pubblico') ? $app->make('tenant.pubblico') : null;
        $guardiaPredefinita = $auth->getDefaultDriver();
        // Le guardie già risolte, con il loro utente: tornano tali e quali
        $guardie = (fn () => $this->guards)->call($auth);

        $manager = new class($app) extends SessionManager
        {
            public function getDefaultDriver(): string
            {
                return 'contesto-di-sistema';
            }
        };
        $manager->extend('contesto-di-sistema', fn () => new ArraySessionHandler(1));
        $vuota = $manager->driver();

        $app->instance('session', $manager);
        $app->instance('session.store', $vuota);
        $app->forgetInstance('tenant.pubblico');
        $app->forgetInstance('auth.driver');
        $auth->forgetGuards();
        foreach (array_keys((array) config('auth.guards', [])) as $nome) {
            $guardia = $auth->guard($nome);
            if (method_exists($guardia, 'setRequest')) {
                $guardia->setRequest(new Request);
            }
        }

        self::$aperti++;
        try {
            return $lavoro();
        } finally {
            self::$aperti--;
            (fn () => $this->guards = $guardie)->call($auth);
            $app->forgetInstance('auth.driver');
            $auth->shouldUse($guardiaPredefinita);
            if ($sessioneManager !== null) {
                $app->instance('session', $sessioneManager);
            } else {
                $app->forgetInstance('session');
            }
            if ($sessioneStore !== null) {
                $app->instance('session.store', $sessioneStore);
            } else {
                $app->forgetInstance('session.store');
            }
            if ($tenantPubblico !== null) {
                $app->instance('tenant.pubblico', $tenantPubblico);
            }
        }
    }
}
