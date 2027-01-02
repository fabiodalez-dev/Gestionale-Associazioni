<?php

namespace App\Providers;

use App\Health\BackupCheck;
use App\Health\IntegritaDatiCheck;
use App\Health\JobFallitiCheck;
use App\Health\PluginCheck;
use App\Health\RiferimentiOrfaniCheck;
use App\Health\RiscrittureCheck;
use App\Health\SchemaAllineatoCheck;
use App\Http\Middleware\EnsureStaff2fa;
use App\Listeners\RegistraAccesso;
use App\Listeners\ScriviLogSicurezza;
use App\Models\Account;
use App\Models\Annuncio;
use App\Models\Appuntamento;
use App\Models\Cessazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\MessaggioSegreteria;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaSegreteria;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Observers\AccountObserver;
use App\Observers\EventoGoogleCalendarObserver;
use App\Observers\PrenotazioneObserver;
use App\Observers\QuotaObserver;
use App\Observers\WebhookObserver;
use App\Services\Accesso\PonteAreaSoci;
use App\Services\Accesso\SessioniOidcSoci;
use App\Services\Backup\MariaDb as DumpMariaDb;
use App\Services\Backup\MySql as DumpMySql;
use App\Services\Backup\RegistroBackup;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Calendario\CalendarioEsterno;
use App\Services\Calendario\GoogleCalendarSpatie;
use App\Services\Email\SmtpPinnedTransport;
use App\Services\Installer\AllineamentoSchemaService;
use App\Services\Operativita\AvvisiTopbar;
use App\Services\Sistema\ComuniItalianiService;
use App\Services\Sistema\CronDiRiserva;
use App\Support\LegameSessione;
use App\Support\ModalitaAsdAttiva;
use App\Support\RitentativiEmail;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View as ViewFacade;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\DebugModeCheck;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CalendarioEsterno::class, GoogleCalendarSpatie::class);
        // Calendario chiusure (#34): senza stato, sostituibile nei test con un finto
        $this->app->singleton(CalendarioAperture::class);

        // Dataset dei comuni caricato una volta per processo (issue #60)
        $this->app->singleton(ComuniItalianiService::class, fn () => new ComuniItalianiService);

        // Modalità ASD per associazione letta una volta per richiesta o job (issue #83)
        $this->app->scoped(ModalitaAsdAttiva::class);

        // Esito dei backup. Qui e non in boot(): deve ascoltare prima del
        // pacchetto, che se la posta non funziona si ferma con un errore
        $this->app->singleton(RegistroBackup::class);
        Event::listen(BackupWasSuccessful::class, [RegistroBackup::class, 'riuscito']);
        Event::listen(BackupHasFailed::class, [RegistroBackup::class, 'fallito']);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // SMTP dei tenant: connessione all'IP validato con SNI del nome originale
        Mail::extend('smtp-pinned', fn (array $config) => SmtpPinnedTransport::crea($config));

        DbDumperFactory::extend('mysql', fn (): DumpMySql => new DumpMySql);
        DbDumperFactory::extend('mariadb', fn (): DumpMariaDb => new DumpMariaDb);

        RitentativiEmail::registra();

        $this->registerHealthChecks();

        // La campanella di ogni pagina del gestionale
        ViewFacade::composer('layouts.topbar', function (View $vista): void {
            $utente = auth()->user();
            if (! $utente instanceof Utente) {
                return;
            }
            // Senza il doppio fattore richiesto niente numeri: qui si arriva solo per attivarlo
            $conAssociazione = ! request()->attributes->getBoolean(EnsureStaff2fa::BLOCCATO)
                && (filled(session('associazione_id')) || (! $utente->isSuperAdmin() && filled($utente->associazione_id)));
            $vista->with(['tenantAttivo' => $conAssociazione, 'daGestire' => app(AvvisiTopbar::class)->per($utente, $conAssociazione)]);
        });

        // Dopo un migrate l'allineamento dello schema non aspetta che scada
        // l'esito "migration in sospeso" messo in cache
        Event::listen(MigrationsEnded::class, function (): void {
            try {
                Cache::forget(AllineamentoSchemaService::chiaveCacheMigrationInSospeso());
            } catch (\Throwable) {
            }
        });

        $this->forzaUrlApplicazione();

        // Il socio dell'area soci è chi è entrato: le sedi assegnate a chi ha aperto anche
        // il pannello nello stesso browser non lo devono nascondere
        Auth::provider('soci', fn (Application $app, array $config): EloquentUserProvider => (new EloquentUserProvider($app->make('hash'), $config['model']))
            ->withQuery(fn (Builder $query) => $query->withoutGlobalScope('sede')));

        // Audit accessi (f.25 piano "Gestione 2"): Login/Failed/Logout
        // di tutte le guard registrati best-effort nella tabella accessi
        Event::subscribe(RegistraAccesso::class);
        Event::subscribe(ScriviLogSicurezza::class);

        // Ultimo giro di ogni attività eseguita dal cron: senza cron la
        // CronDiRiserva recupera dal web solo quelle rimaste indietro (#68)
        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $evento): void {
            Cache::forever(CronDiRiserva::chiaveUltimoGiro($evento->task), now()->getTimestamp());
        });

        // Sessioni di staff, account pubblici e soci legate alla credenziale con cui nascono:
        // si legano al login, così un cambio di password o di verifica email
        // chiude anche la sessione di chi non ha mai fatto una richiesta protetta
        Event::listen(Login::class, function (Login $evento): void {
            if (in_array($evento->guard, ['web', 'account', 'socio'], true) && app()->bound('request') && request()->hasSession()) {
                LegameSessione::aggiorna(request(), $evento->guard, $evento->user);
                if ($evento->guard === 'socio') {
                    // Un accesso proprio non dipende più dal pannello
                    request()->session()->forget(PonteAreaSoci::SESSIONE);
                    SessioniOidcSoci::dimentica(request());
                }
            }
        });

        Socio::observe(WebhookObserver::class);
        RichiestaIscrizione::observe(WebhookObserver::class);
        Quota::observe(WebhookObserver::class);
        Donazione::observe(WebhookObserver::class);
        Prenotazione::observe(WebhookObserver::class);
        Evento::observe(WebhookObserver::class);
        Cessazione::observe(WebhookObserver::class);
        Tessera::observe(WebhookObserver::class);
        RispostaModulo::observe(WebhookObserver::class);
        RegistrazioneProtocollo::observe(WebhookObserver::class);
        RichiestaSegreteria::observe(WebhookObserver::class);
        MessaggioSegreteria::observe(WebhookObserver::class);
        Appuntamento::observe(WebhookObserver::class);
        Annuncio::observe(WebhookObserver::class);
        Verbale::observe(WebhookObserver::class);
        VerbaleFirmatario::observe(WebhookObserver::class);
        RegistroArchiviato::observe(WebhookObserver::class);

        // Sincronizzazione eventi → Google Calendar (solo associazioni che l'hanno attivata)
        Evento::observe(EventoGoogleCalendarObserver::class);

        // Estratto conto del socio (issue #61): righe dalle quote e dalle
        // prenotazioni a pagamento, riallineate quando l'account cambia socio
        Quota::observe(QuotaObserver::class);
        Prenotazione::observe(PrenotazioneObserver::class);
        Account::observe(AccountObserver::class);

        // Gli allegati di un verbale fanno parte di ciò che si firma: dopo la prima firma non cambiano
        $verbaleAperto = function (Media $media): void {
            if ($media->model_type === (new Verbale)->getMorphClass()) {
                Verbale::allTenants()->lockForUpdate()->find($media->model_id)?->controllaNonFirmato();
            }
        };
        Media::saving($verbaleAperto);
        Media::deleting($verbaleAperto);
    }

    /**
     * Health check applicativi (miglioramento n. 20).
     *
     * Eseguiti da health:check (schedulato in routes/console.php) e
     * consultabili sulla rotta protetta /health:
     * - database raggiungibile;
     * - coda attiva (heartbeat: health:queue-check-heartbeat);
     * - scheduler attivo (heartbeat: health:schedule-check-heartbeat);
     * - spazio disco usato (warning oltre 70%, errore oltre 90%);
     * - job falliti nelle ultime 24 ore (warning da 1, errore oltre 10);
     * - esito dell'ultimo allineamento dello schema (app:allinea-schema);
     * - riscrittura degli URL funzionante (l'app chiama APP_URL/up);
     * - debug mode spento — registrato solo in produzione, dove
     *   APP_DEBUG=true sarebbe un problema di sicurezza.
     */
    private function registerHealthChecks(): void
    {
        // Conta anche i token sbagliati, a parte dalle altre rotte
        RateLimiter::for('salute', fn (Request $request) => Limit::perMinute(30)->by('salute|'.$request->ip()));

        $checks = [
            DatabaseCheck::new(),
            QueueCheck::new()->failWhenHealthJobTakesLongerThanMinutes(10),
            ScheduleCheck::new()->heartbeatMaxAgeInMinutes(5),
            UsedDiskSpaceCheck::new()
                ->warnWhenUsedSpaceIsAbovePercentage(70)
                ->failWhenUsedSpaceIsAbovePercentage(90),
            JobFallitiCheck::new()->label('Job falliti (24 ore)')->failWhenMoreThan(10),
            SchemaAllineatoCheck::new()->label('Schema del database allineato'),
            RiscrittureCheck::new()->label('Riscrittura degli URL (.htaccess)'),
            RiferimentiOrfaniCheck::new()->label('Riferimenti a dati eliminati'),
            IntegritaDatiCheck::new()->label('Integrità dei dati'),
            PluginCheck::new()->label('Plugin'),
            BackupCheck::new()->label('Backup'),
        ];

        if ($this->app->environment('production')) {
            $checks[] = DebugModeCheck::new();
        }

        Health::checks($checks);
    }

    /**
     * Fuori dallo sviluppo locale tutti gli URL generati (link nelle email, redirect)
     * partono da APP_URL e non dall'Host della richiesta, che il client può falsificare
     * (password reset poisoning). Prima dell'installazione APP_URL non è ancora affidabile.
     */
    private function forzaUrlApplicazione(): void
    {
        $url = (string) config('app.url');
        if ($url === '' || $this->app->environment('local') || $this->app->runningUnitTests()
            || ! is_file((string) config('installer.lock_file'))) {
            return;
        }

        URL::forceRootUrl($url);
        if (str_starts_with($url, 'https://')) {
            URL::forceScheme('https');
        }
    }
}
