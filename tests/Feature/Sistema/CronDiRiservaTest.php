<?php

namespace Tests\Feature\Sistema;

use App\Jobs\ConsegnaWebhook;
use App\Jobs\RenderBloccoTessere;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\ComunicazioneProgrammata;
use App\Models\EmailQueue;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Email\TenantMailer;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Services\Sistema\CronDiRiserva;
use App\Services\Sistema\StatoCron;
use Illuminate\Console\Command;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Attività programmate eseguite dal web quando il cron manca (#68).
 */
class CronDiRiservaTest extends TestCase
{
    use RefreshDatabase;

    private const BATTITO = 'health:checks:schedule:latestHeartbeatAt';

    private string $lockFile;

    private int $giornaliera = 0;

    private int $ogniCinque = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lockFile = sys_get_temp_dir().'/cronriserva_'.uniqid().'.lock';
        file_put_contents($this->lockFile, 'installata');
        // EnsureInstalled come in produzione: app installata, hook attivo
        config(['installer.lock_file' => $this->lockFile, 'installer.enforce_in_tests' => true]);
        Cache::flush();
        $this->withoutDefer();
    }

    protected function tearDown(): void
    {
        File::delete($this->lockFile);
        parent::tearDown();
    }

    /** Scheduler di prova al posto di quello di routes/console.php. */
    private function schedulerDiProva(): Schedule
    {
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);

        $schedule->call(function (): void {
            $this->giornaliera++;
        })->dailyAt('07:00')->name('prova-giornaliera');
        $schedule->call(function (): void {
            $this->ogniCinque++;
        })->everyFiveMinutes()->name('prova-ogni-cinque');

        return $schedule;
    }

    private function evento(string $nome): Event
    {
        foreach (app(Schedule::class)->events() as $evento) {
            if (str_contains((string) ($evento->description ?? $evento->command), $nome)) {
                return $evento;
            }
        }
        $this->fail("Attività {$nome} non pianificata");
    }

    private function ultimoGiro(string $nome, \DateTimeInterface $quando): void
    {
        Cache::forever(CronDiRiserva::chiaveUltimoGiro($this->evento($nome)), $quando->getTimestamp());
    }

    // ------------------------------------------------------------------
    // Scenario completo dal web
    // ------------------------------------------------------------------

    public function test_senza_cron_un_get_fa_avanzare_la_lista_d_attesa_e_spedisce_le_email(): void
    {
        Mail::fake();
        $this->travelTo(now()->setTime(10, 2, 30));

        // Evento pieno: il primo deve pagare entro 30 minuti, il secondo aspetta
        $evento = Evento::factory()->pubblicato()->conCapienza(1)->aPagamento()->create();
        $service = app(PrenotazioneService::class);
        $inAttesa = $service->crea(Account::factory()->create(['associazione_id' => $evento->associazione_id]), $evento, 1);
        $inLista = $service->crea(Account::factory()->create(['associazione_id' => $evento->associazione_id]), $evento, 1);
        $this->assertSame(Prenotazione::STATO_IN_ATTESA_PAGAMENTO, $inAttesa->stato);
        $this->assertSame(Prenotazione::STATO_LISTA_ATTESA, $inLista->stato);

        // Un'email in coda per un'associazione con SMTP configurato
        $associazione = Associazione::factory()->create();
        $this->smtp($associazione);
        $email = EmailQueue::create([
            'associazione_id' => $associazione->id, 'batch_id' => (string) Str::uuid(),
            'to_email' => 'socio@example.com', 'subject' => 'Convocazione', 'body_html' => '<p>Ciao</p>',
            'status' => EmailQueue::STATUS_PENDING,
        ]);
        $inviate = [];
        $this->mock(TenantMailer::class, function ($mock) use (&$inviate) {
            $mock->shouldReceive('send')->andReturnUsing(function (SmtpSetting $smtp, string $to) use (&$inviate) {
                $inviate[] = $to;

                return ['success' => true, 'error' => null];
            });
        });

        // Il cron ha girato l'ultima volta mezz'ora fa: tutte le attività
        // risultano già eseguite, tranne le due che non possono aspettare
        $this->travel(31)->minutes();
        foreach (app(Schedule::class)->events() as $evento) {
            Cache::forever(CronDiRiserva::chiaveUltimoGiro($evento), now()->getTimestamp());
        }
        $this->ultimoGiro('prenotazioni:gestisci-scadenze', now()->subMinutes(31));
        $this->ultimoGiro('emails:process-queue', now()->subMinutes(31));

        $this->get('/login')->assertOk();

        $this->assertSame(Prenotazione::STATO_SCADUTA, Prenotazione::allTenants()->findOrFail($inAttesa->id)->stato);
        $this->assertNotSame(Prenotazione::STATO_LISTA_ATTESA, Prenotazione::allTenants()->findOrFail($inLista->id)->stato, 'La lista d\'attesa avanza');
        $this->assertSame(EmailQueue::STATUS_SENT, $email->fresh()->status);
        $this->assertSame(['socio@example.com'], $inviate);
        $this->assertNull(app(StatoCron::class)->ultimoBattito(), 'Il battito del cron non viene mai scritto dal web');
    }

    public function test_senza_cron_una_comunicazione_programmata_parte_alla_prima_visita(): void
    {
        $this->travelTo(now()->setTime(10, 2, 30));
        $associazione = Associazione::factory()->create();
        $this->smtp($associazione);
        Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO, 'email' => 'socio@example.com']);
        ComunicazioneProgrammata::create([
            'associazione_id' => $associazione->id, 'tipo' => ComunicazioneProgrammata::TIPO_COMUNICAZIONE,
            'oggetto' => 'Avviso', 'corpo_html' => '<p>Ciao {NOME}</p>', 'invia_dal' => now()->subMinutes(5),
        ]);
        $this->mock(TenantMailer::class)->shouldReceive('send')->once()->andReturn(['success' => true, 'error' => null]);
        foreach (app(Schedule::class)->events() as $evento) {
            Cache::forever(CronDiRiserva::chiaveUltimoGiro($evento), now()->getTimestamp());
        }
        $this->ultimoGiro('comunicazioni:invia-programmate', now()->subMinutes(31));
        $this->ultimoGiro('emails:process-queue', now()->subMinutes(31));

        $this->get('/login')->assertOk();

        // Accodata e spedita nella stessa visita
        $this->assertSame(EmailQueue::STATUS_SENT, EmailQueue::allTenants()->sole()->status);
    }

    public function test_con_il_cron_attivo_un_get_non_fa_nulla(): void
    {
        $this->schedulerDiProva();
        $this->travelTo(now()->setTime(9, 0));
        $this->ultimoGiro('prova-giornaliera', now()->subDay());
        Cache::put(self::BATTITO, now()->subMinute()->getTimestamp());

        $this->get('/login')->assertOk();

        $this->assertSame(0, $this->giornaliera);
        $this->assertFalse(app(CronDiRiserva::class)->necessario());
    }

    public function test_un_giornaliero_saltato_si_recupera_una_volta_sola_anche_con_due_get(): void
    {
        $this->schedulerDiProva();
        $this->travelTo(now()->setTime(9, 0));
        // L'ultima volta il cron l'ha eseguita ieri alle 7
        $this->ultimoGiro('prova-giornaliera', now()->subDay()->setTime(7, 0, 30));

        $this->get('/login')->assertOk();
        $this->get('/login')->assertOk();
        $this->assertSame(1, $this->giornaliera);

        // Minuti dopo, con il tentativo di nuovo libero: già recuperata
        $this->travel(3)->minutes();
        $this->get('/login')->assertOk();
        $this->assertSame(1, $this->giornaliera);

        // Il giorno dopo, alle 7 passate, riparte una volta
        $this->travelTo(now()->addDay()->setTime(7, 10));
        $this->get('/login')->assertOk();
        $this->assertSame(2, $this->giornaliera);
    }

    public function test_niente_in_manutenzione_su_up_e_con_app_non_installata(): void
    {
        $this->schedulerDiProva();
        $this->travelTo(now()->setTime(9, 0));
        $this->ultimoGiro('prova-giornaliera', now()->subDay());

        $this->get('/up');
        $this->assertSame(0, $this->giornaliera);

        $this->app->maintenanceMode()->activate([]);
        try {
            $riserva = app(CronDiRiserva::class);
            $riserva->pianifica(request()->create('/login'));
            $this->assertSame(0, $this->giornaliera);
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        File::delete($this->lockFile);
        $this->assertFalse(app(CronDiRiserva::class)->necessario());
    }

    // ------------------------------------------------------------------
    // Contesto: le attività girano come dal cron, non come il visitatore
    // ------------------------------------------------------------------

    /**
     * Pianifica un'attività che annota chi vede e cosa vede; i GET che
     * seguono la fanno partire dopo la risposta, come in produzione.
     *
     * @return \ArrayObject<string, mixed>
     */
    private function attivitaCheAnnotaIlContesto(): \ArrayObject
    {
        /** @var \ArrayObject<string, mixed> $visto */
        $visto = new \ArrayObject([]);
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);
        $schedule->call(function () use ($visto): void {
            $nuovo = Socio::factory()->make(['associazione_id' => null]);
            $visto['utente'] = auth()->id();
            $visto['tenant'] = Socio::currentAssociazioneId();
            $visto['tenant_pubblico'] = app()->bound('tenant.pubblico');
            $visto['soci'] = Socio::count();
            $visto['associazione_nuovo'] = (function () use ($nuovo) {
                $nuovo->getConnection()->beginTransaction();
                try {
                    $nuovo->save();

                    return $nuovo->associazione_id;
                } catch (\Throwable) {
                    return 'errore';
                } finally {
                    $nuovo->getConnection()->rollBack();
                }
            })();
        })->everyFiveMinutes()->name('prova-contesto');

        $this->travelTo(now()->setTime(10, 7));
        $this->ultimoGiro('prova-contesto', now()->subMinutes(10));
        $this->withDefer();

        return $visto;
    }

    public function test_la_visita_di_un_utente_staff_non_restringe_le_attivita_al_suo_tenant(): void
    {
        $a = Associazione::factory()->create();
        $b = Associazione::factory()->create();
        Socio::factory()->create(['associazione_id' => $a->id]);
        Socio::factory()->create(['associazione_id' => $b->id]);
        $staff = Utente::factory()->adminAssociazione()->create(['associazione_id' => $b->id]);
        $visto = $this->attivitaCheAnnotaIlContesto();

        $this->actingAs($staff)->get('/login');

        $this->assertArrayHasKey('soci', $visto->getArrayCopy(), 'L\'attività è partita dopo la risposta');
        $this->assertNull($visto['utente'], 'Nessun utente autenticato durante le attività');
        $this->assertNull($visto['tenant'], 'Nessuno scope di tenant: le attività vedono tutte le associazioni');
        $this->assertSame(2, $visto['soci']);
        $this->assertNotSame($b->id, $visto['associazione_nuovo'], 'L\'hook creating non usa il tenant del visitatore');

        // Dopo, il visitatore è ancora lui
        $this->assertAuthenticatedAs($staff);
    }

    public function test_una_pagina_pubblica_con_slug_non_restringe_le_attivita_al_suo_tenant(): void
    {
        $a = Associazione::factory()->create();
        $b = Associazione::factory()->create(['slug' => 'tenant-pubblico-b', 'frontend_pubblico_attivo' => true]);
        Socio::factory()->create(['associazione_id' => $a->id]);
        Socio::factory()->create(['associazione_id' => $b->id]);
        $visto = $this->attivitaCheAnnotaIlContesto();

        $this->get('/a/tenant-pubblico-b')->assertOk();

        $this->assertArrayHasKey('soci', $visto->getArrayCopy(), 'L\'attività è partita dopo la risposta');
        $this->assertFalse($visto['tenant_pubblico']);
        $this->assertNull($visto['tenant']);
        $this->assertSame(2, $visto['soci']);
        $this->assertSame($b->id, app('tenant.pubblico'), 'Il tenant della pagina torna al suo posto');
    }

    public function test_dove_la_risposta_non_si_chiude_prima_il_visitatore_non_aspetta(): void
    {
        $this->schedulerDiProva();
        $this->travelTo(now()->setTime(9, 0));
        $this->ultimoGiro('prova-giornaliera', now()->subDay());
        // Apache mod_php o CGI: niente fastcgi_finish_request né litespeed_finish_request
        $this->app->instance(CronDiRiserva::class, new class(app(StatoCron::class)) extends CronDiRiserva
        {
            protected function rispostaChiusaPrima(): bool
            {
                return false;
            }
        });

        $this->get('/login')->assertOk();

        $this->assertSame(0, $this->giornaliera, 'Senza chiusura anticipata le attività restano al cron');
        $this->assertTrue(app(CronDiRiserva::class)->necessario());
    }

    // ------------------------------------------------------------------
    // Recupero delle occorrenze
    // ------------------------------------------------------------------

    public function test_primo_passaggio_segna_solo_il_punto_di_partenza_poi_una_volta_per_intervallo(): void
    {
        $this->schedulerDiProva();
        $this->travelTo(now()->setTime(10, 1));
        $riserva = app(CronDiRiserva::class);

        $this->assertTrue($riserva->necessario());
        $this->assertSame([], $riserva->esegui(), 'Niente raffica alla prima visita');

        $this->travelTo(now()->setTime(10, 7));
        $this->assertContains('prova-ogni-cinque', $riserva->esegui());
        $this->assertSame(1, $this->ogniCinque);

        $this->travelTo(now()->setTime(10, 8));
        $riserva->esegui();
        $this->assertSame(1, $this->ogniCinque);

        // Ore di silenzio: una volta sola, non una per ogni occorrenza persa
        $this->travelTo(now()->setTime(14, 0));
        $riserva->esegui();
        $this->assertSame(2, $this->ogniCinque);
    }

    public function test_prima_le_attivita_prioritarie_e_il_resto_aspetta_se_finisce_il_tempo(): void
    {
        $schedule = $this->schedulerDiProva();
        $ordine = [];
        Artisan::command('prenotazioni:gestisci-scadenze', function () use (&$ordine) {
            $ordine[] = 'scadenze';
        });
        $schedule->command('prenotazioni:gestisci-scadenze')->everyMinute();
        $this->travelTo(now()->setTime(9, 0));
        $this->ultimoGiro('prova-giornaliera', now()->subDay());
        $this->ultimoGiro('prenotazioni:gestisci-scadenze', now()->subMinutes(10));

        $eseguite = app(CronDiRiserva::class)->esegui();
        $this->assertSame(['prenotazioni:gestisci-scadenze', 'prova-giornaliera'], array_slice($eseguite, 0, 2));
        $this->assertSame(['scadenze'], $ordine);

        // Budget esaurito: niente, e l'attività resta da recuperare
        $this->ultimoGiro('prova-giornaliera', now()->subDay());
        $this->assertSame([], app(CronDiRiserva::class)->esegui(0));
        $this->assertSame(1, $this->giornaliera);
        $this->assertContains('prova-giornaliera', app(CronDiRiserva::class)->esegui());
    }

    public function test_senza_cron_i_webhook_partono_dopo_le_email(): void
    {
        $this->schedulerDiProva();
        config(['queue.default' => 'database']);
        $ordine = [];
        $this->app['events']->listen(JobProcessing::class, function (JobProcessing $evento) use (&$ordine): void {
            $ordine[] = $evento->job->getQueue();
        });
        // Accodata per prima, parte per ultima
        ConsegnaWebhook::dispatch((string) Str::uuid());
        dispatch(function (): void {});
        // Due giri: oltre i 128 MB di PHPUnit il worker si ferma dopo il primo lavoro
        app(CronDiRiserva::class)->esegui();
        app(CronDiRiserva::class)->esegui();
        $this->assertSame(['default', ConsegnaWebhook::CODA], $ordine);
    }

    /**
     * Dal web la coda si smaltisce entro il tempo della richiesta: un blocco
     * della stampa massiva (timeout 300 s) verrebbe ucciso a metà. La sua
     * coda dedicata resta al worker vero, che la elabora.
     */
    public function test_la_coda_della_stampa_resta_al_worker_vero(): void
    {
        $this->schedulerDiProva();
        config(['queue.default' => 'database']);
        $coda = Queue::connection('database');
        $coda->push(CallQueuedClosure::create(function (): void {
            Cache::put('cron-di-riserva-test:job-predefinito', true);
        }));
        $coda->pushOn(StampaMassivaInCoda::CODA, new RenderBloccoTessere((string) Str::uuid(), [], (string) Str::uuid(), 1));

        $this->assertContains('queue:work', app(CronDiRiserva::class)->esegui());

        $this->assertTrue(Cache::get('cron-di-riserva-test:job-predefinito'));
        $this->assertSame([StampaMassivaInCoda::CODA], DB::table('jobs')->pluck('queue')->all());

        // Il worker del cron vero (StatoCron::code) la elabora: il lotto
        // inesistente fa fallire il job, che esce dalla coda
        Artisan::call('queue:work', ['--queue' => app(StatoCron::class)->code(), '--stop-when-empty' => true]);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_i_comandi_girano_nello_stesso_processo_con_gli_argomenti_intatti(): void
    {
        $schedule = $this->schedulerDiProva();
        $ricevuti = null;
        Artisan::command('prova:riserva {tipo} {--model=*} {--force}', function () use (&$ricevuti) {
            /** @var Command $this */
            $ricevuti = [$this->argument('tipo'), $this->option('model'), $this->option('force')];
        });
        $schedule->command('prova:riserva', ['tutti', '--model' => ['App\Models\Socio', 'App\Models\Evento'], '--force'])->hourly()->withoutOverlapping();
        $this->travelTo(now()->setTime(8, 30));
        $this->ultimoGiro('prova:riserva', now()->subHour());

        $this->assertContains('prova:riserva tutti --model=App\\Models\\Socio --model=App\\Models\\Evento --force', app(CronDiRiserva::class)->esegui());
        $this->assertSame(['tutti', ['App\Models\Socio', 'App\Models\Evento'], true], $ricevuti);
        $this->assertFalse($this->evento('prova:riserva')->mutex->exists($this->evento('prova:riserva')), 'Mutex rilasciato');
    }

    public function test_attivita_in_corso_dal_cron_non_si_sovrappone(): void
    {
        $schedule = $this->schedulerDiProva();
        $eseguito = false;
        Artisan::command('prova:lunga', function () use (&$eseguito) {
            $eseguito = true;
        });
        $evento = $schedule->command('prova:lunga')->everyMinute()->withoutOverlapping();
        $this->travelTo(now()->setTime(8, 30));
        $this->ultimoGiro('prova:lunga', now()->subMinutes(5));
        $evento->mutex->create($evento); // il cron vero la sta eseguendo

        app(CronDiRiserva::class)->esegui();

        $this->assertFalse($eseguito);
    }

    public function test_se_il_processo_muore_a_meta_il_mutex_scade_in_pochi_minuti_non_in_24_ore(): void
    {
        $schedule = $this->schedulerDiProva();
        $scadenze = [];
        // Il processo web ucciso a metà (timeout di PHP o di FPM) non arriva
        // al finally che rilascia il mutex: conta quando scade da solo
        $controlla = function (string $nome) use (&$scadenze): void {
            $evento = $this->evento($nome);
            $adesso = now();
            Date::setTestNow($adesso->copy()->addMinutes(CronDiRiserva::MINUTI_MUTEX)->addSecond());
            // Il cron vero, ripartito, riesce a prenderlo?
            $scadenze[] = ! $evento->mutex->create($evento);
            Date::setTestNow($adesso);
        };
        Artisan::command('prova:interrotta', fn () => $controlla('prova:interrotta'));
        $schedule->command('prova:interrotta')->everyMinute()->withoutOverlapping();
        $schedule->call(fn () => $controlla('prova-interrotta-callback'))
            ->everyMinute()->name('prova-interrotta-callback')->withoutOverlapping();
        $this->travelTo(now()->setTime(8, 30));
        $this->ultimoGiro('prova:interrotta', now()->subMinutes(5));
        $this->ultimoGiro('prova-interrotta-callback', now()->subMinutes(5));

        $eseguite = app(CronDiRiserva::class)->esegui();

        $this->assertContains('prova:interrotta', $eseguite);
        $this->assertContains('prova-interrotta-callback', $eseguite);
        $this->assertSame([false, false], $scadenze, 'Oltre MINUTI_MUTEX il mutex preso dal web è già scaduto');
        // Per il cron vero resta la scadenza scelta in routes/console.php
        $this->assertSame(1440, $this->evento('prova-interrotta-callback')->expiresAt);
        $this->assertSame(1440, $this->evento('prova:interrotta')->expiresAt);
    }

    public function test_esclusi_i_battiti_di_health_e_il_backup(): void
    {
        $this->travelTo(now()->setTime(2, 30));
        foreach (app(Schedule::class)->events() as $evento) {
            Cache::forever(CronDiRiserva::chiaveUltimoGiro($evento), now()->getTimestamp());
        }
        $this->travel(2)->days();
        $schedule = app(Schedule::class);
        $esclusi = ['health:schedule-check-heartbeat', 'health:queue-check-heartbeat', 'backup:run', 'backup:richiesto', 'backup:copia-fuori'];
        $eventi = array_filter($schedule->events(), fn (Event $e) => array_intersect($esclusi, CronDiRiserva::dividi((string) $e->command)) !== []);
        $this->assertCount(5, $eventi, 'Le attività escluse sono pianificate in routes/console.php');

        // Solo le escluse restano pianificate, così il test non lancia tutto il resto
        $this->app->instance(Schedule::class, new class($eventi) extends Schedule
        {
            /** @param  array<Event>  $eventi */
            public function __construct(private readonly array $eventi)
            {
                parent::__construct();
            }

            public function events()
            {
                return array_values($this->eventi);
            }
        });

        $this->assertSame([], app(CronDiRiserva::class)->esegui());
        $this->assertNull(app(StatoCron::class)->ultimoBattito(), '/health continua a segnalare che il cron manca');
    }

    public function test_dividi_rispetta_le_virgolette_della_shell(): void
    {
        $this->assertSame(
            ['model:prune', '--model=App\Models\Socio', '--model=it\'s', 'a b', 'c"d'],
            CronDiRiserva::dividi("model:prune --model='App\\Models\\Socio' --model='it'\\''s' 'a b' \"c\\\"d\"")
        );
    }

    public function test_il_cron_vero_aggiorna_l_ultimo_giro(): void
    {
        // Tempo fermo: senza, l'evento e il controllo possono cadere in due
        // secondi diversi e il test fallisce a caso
        $this->freezeTime();
        $schedule = $this->schedulerDiProva();
        Artisan::command('prova:cron', fn () => null);
        $schedule->command('prova:cron')->everyMinute();
        $evento = $this->evento('prova:cron');

        event(new ScheduledTaskFinished($evento, 0.1));

        $this->assertSame(now()->getTimestamp(), Cache::get(CronDiRiserva::chiaveUltimoGiro($evento)));
    }

    private function smtp(Associazione $associazione): SmtpSetting
    {
        return SmtpSetting::create([
            'associazione_id' => $associazione->id,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_user' => 'utente',
            'smtp_pass_encrypted' => 'segretissima', 'smtp_encryption' => 'tls',
            'from_email' => 'noreply@example.com', 'from_name' => 'Associazione Test', 'max_per_hour' => 100,
        ]);
    }
}
