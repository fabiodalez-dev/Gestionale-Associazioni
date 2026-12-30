<?php

namespace App\Services\Sistema;

use App\Jobs\ConsegnaWebhook;
use App\Support\ContestoDiSistema;
use App\Support\LockNominato;
use Cron\CronExpression;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

use function Illuminate\Support\defer;

/**
 * Il gestionale funziona anche senza cron (#68). Se lo scheduler non batte
 * da più di MINUTI_SILENZIO minuti, al più una richiesta web al minuto, dopo
 * aver inviato la risposta, recupera le attività programmate che nel
 * frattempo sarebbero dovute partire e svuota la coda dei job. Con il cron
 * attivo non fa nulla, e nemmeno dove la risposta non si può chiudere prima
 * (Apache mod_php, CGI): il visitatore aspetterebbe la fine del lavoro.
 *
 * - Ogni attività saltata si recupera una volta sola, non una per ogni
 *   occorrenza persa: si confronta l'ultima occorrenza prevista
 *   (CronExpression::getPreviousRunDate) con ultimo_giro:*, scritto sia dal
 *   cron vero (listener su ScheduledTaskFinished) sia da qui.
 * - I comandi girano nello stesso processo con Artisan::call: dal web il
 *   binario PHP può essere php-fpm e proc_open spesso è disabilitato.
 * - Prima le attività che non possono aspettare (scadenze delle
 *   prenotazioni, coda email), poi le altre, poi queue:work con il tempo che
 *   resta, sulla coda predefinita e poi su quella dei webhook: la stampa
 *   massiva ha una coda sua (StampaMassivaInCoda::CODA) che resta al cron vero. Quello che non ci
 *   sta nel budget passa alla visita successiva.
 * - Girano in un contesto di sistema (ContestoDiSistema): né l'utente né
 *   la sessione né il tenant pubblico della visita che le fa partire.
 * - Un lock con nome (GET_LOCK su MySQL) impedisce due esecuzioni insieme;
 *   il mutex withoutOverlapping di ogni attività evita di sovrapporsi al
 *   cron se riparte proprio in quel momento.
 */
class CronDiRiserva
{
    /** Silenzio dello scheduler oltre il quale si supplisce dal web (come lo ScheduleCheck di /health). */
    public const MINUTI_SILENZIO = 5;

    /** Tempo massimo di lavoro per richiesta, coda compresa. */
    public const SECONDI_BUDGET = 20;

    /**
     * Scadenza del mutex withoutOverlapping preso dal web. Se PHP o FPM
     * uccidono il processo a metà di un'attività il finally che lo rilascia
     * non gira: con la scadenza predefinita (1440 minuti) l'attività
     * resterebbe ferma un giorno intero, per la riserva e per il cron vero.
     * Nessun processo web vive tanto.
     */
    public const MINUTI_MUTEX = 10;

    public const PREFISSO_ULTIMO_GIRO = 'ultimo_giro:';

    private const CHIAVE_TENTATIVO = 'cron-di-riserva:tentativo';

    private const LOCK = 'cron-di-riserva';

    /** Eseguite per prime: chi aspetta un posto o un'email non può aspettare i giornalieri. */
    private const PRIORITARIE = [
        'prenotazioni:gestisci-scadenze',
        'comunicazioni:invia-programmate',
        'emails:process-queue',
    ];

    /** Mai dal web. */
    private const ESCLUSE = [
        // I battiti di /health: scritti da qui nasconderebbero che il cron manca
        'health:schedule-check-heartbeat',
        'health:queue-check-heartbeat',
        // Troppo lungo per una richiesta web: resta al cron
        'backup:run',
        'backup:richiesto',
        'backup:copia-fuori',
        // La coda si smaltisce a parte, con il tempo che resta
        'queue:work',
    ];

    public function __construct(private readonly StatoCron $statoCron) {}

    public static function chiaveUltimoGiro(Event $event): string
    {
        return self::PREFISSO_ULTIMO_GIRO.$event->mutexName();
    }

    /** App installata e scheduler muto da più di MINUTI_SILENZIO minuti. */
    public function necessario(): bool
    {
        if (! is_file((string) config('installer.lock_file'))) {
            return false;
        }

        $battito = $this->statoCron->ultimoBattito();

        return $battito === null || $battito->lt(now()->subMinutes(self::MINUTI_SILENZIO));
    }

    /**
     * Dalla richiesta web: al più un tentativo al minuto, eseguito dopo la
     * risposta. Niente durante l'installer, in manutenzione, su /up e dove
     * la risposta non si chiude prima del lavoro differito.
     */
    public function pianifica(Request $request): void
    {
        if ($request->is('up', 'install', 'install/*') || app()->isDownForMaintenance() || ! $this->rispostaChiusaPrima() || ! $this->necessario()) {
            return;
        }

        if (! Cache::add(self::CHIAVE_TENTATIVO, now()->getTimestamp(), 60)) {
            return;
        }

        defer(function (): void {
            try {
                $this->esegui();
            } catch (\Throwable $e) {
                Log::warning('CronDiRiserva: esecuzione fallita', ['error' => $e->getMessage()]);
            }
        }, 'cron-di-riserva', always: true);
    }

    /**
     * Il visitatore riceve la risposta prima del lavoro differito solo con
     * PHP-FPM (fastcgi_finish_request) o LiteSpeed (litespeed_finish_request).
     * Con Apache mod_php o CGI la connessione resterebbe aperta per tutto il
     * budget: lì le attività restano al cron, che la dashboard chiede comunque
     * di configurare. In console (test) nessun visitatore aspetta.
     */
    protected function rispostaChiusaPrima(): bool
    {
        return function_exists('fastcgi_finish_request')
            || function_exists('litespeed_finish_request')
            || app()->runningInConsole();
    }

    /**
     * Recupera le attività scadute e smaltisce la coda, entro il budget.
     *
     * @return list<string> le attività eseguite (vuota anche se il lock era occupato)
     */
    public function esegui(int $budgetSecondi = self::SECONDI_BUDGET): array
    {
        $inizio = microtime(true);
        $eseguite = [];

        // Come dal cron: senza l'utente, la sessione e il tenant pubblico
        // della richiesta, che lo scope di BelongsToAssociazione leggerebbe
        ContestoDiSistema::esegui(function () use (&$eseguite, $inizio, $budgetSecondi): void {
            $this->eseguiNelBudget($eseguite, $inizio, $budgetSecondi);
        });

        if ($eseguite !== []) {
            Log::info('CronDiRiserva: attività eseguite dal web in assenza di cron', ['attivita' => $eseguite]);
        }

        return $eseguite;
    }

    /**
     * @param  list<string>  $eseguite
     */
    private function eseguiNelBudget(array &$eseguite, float $inizio, int $budgetSecondi): void
    {
        LockNominato::tenta(self::LOCK, function () use (&$eseguite, $inizio, $budgetSecondi): void {
            // Dal web: il lavoro continua anche se il visitatore chiude la
            // pagina, con un tempo massimo nuovo. In console (test, worker)
            // il limite resterebbe per tutto il processo: lì non si tocca
            ignore_user_abort(true);
            if (! app()->runningInConsole() && function_exists('set_time_limit')) {
                @set_time_limit($budgetSecondi + 30);
            }

            // Dal web routes/console.php non è caricato: senza, Schedule è vuoto
            app(ConsoleKernel::class)->bootstrap();

            foreach ($this->eventiInOrdine() as $event) {
                if (microtime(true) - $inizio >= $budgetSecondi) {
                    break;
                }
                if ($this->daRecuperare($event) && $this->eseguiEvento($event)) {
                    $eseguite[] = $this->nome($event);
                }
            }

            $restante = (int) floor($budgetSecondi - (microtime(true) - $inizio));
            if ($restante >= 1 && ! in_array(config('queue.default'), ['sync', 'null'], true)) {
                try {
                    // Prima la coda predefinita, poi i webhook: i job lunghi (stampa massiva,
                    // StampaMassivaInCoda::CODA) supererebbero il tempo della
                    // richiesta e verrebbero uccisi a metà. Restano al cron vero
                    Artisan::call('queue:work', [
                        '--queue' => StatoCron::codaPredefinita().','.ConsegnaWebhook::CODA,
                        '--stop-when-empty' => true,
                        '--max-time' => $restante,
                    ]);
                    $eseguite[] = 'queue:work';
                } catch (\Throwable $e) {
                    Log::warning('CronDiRiserva: queue:work fallito', ['error' => $e->getMessage()]);
                }
            }
        }, $budgetSecondi + 60);
    }

    /** @return list<Event> prima le prioritarie, poi le altre nell'ordine di routes/console.php */
    private function eventiInOrdine(): array
    {
        $prioritarie = [];
        $altre = [];
        foreach (app(Schedule::class)->events() as $event) {
            $comando = $this->comando($event)[0] ?? null;
            if ($comando !== null && in_array($comando, self::ESCLUSE, true)) {
                continue;
            }
            if ($comando !== null && in_array($comando, self::PRIORITARIE, true)) {
                $prioritarie[array_search($comando, self::PRIORITARIE, true)] = $event;
            } else {
                $altre[] = $event;
            }
        }
        ksort($prioritarie);

        return [...array_values($prioritarie), ...$altre];
    }

    /**
     * Doveva partire dopo l'ultimo giro? Senza ultimo giro noto (cron mai
     * partito, cache svuotata) segna solo il punto di partenza: niente
     * raffica di tutte le attività della giornata alla prima visita.
     */
    private function daRecuperare(Event $event): bool
    {
        if (! $event->runsInEnvironment((string) app()->environment())) {
            return false;
        }

        $chiave = self::chiaveUltimoGiro($event);
        $ultimo = Cache::get($chiave);
        if (! is_numeric($ultimo)) {
            Cache::forever($chiave, now()->getTimestamp());

            return false;
        }

        $adesso = Date::now();
        if ($event->timezone) {
            $adesso = $adesso->setTimezone($event->timezone);
        }
        $previsto = (new CronExpression($event->expression))->getPreviousRunDate($adesso, 0, true);

        return $previsto->getTimestamp() > (int) $ultimo && $event->filtersPass(app());
    }

    /**
     * Il giro viene segnato prima di eseguire: un'attività che fallisce non
     * si ripete a ogni visita, aspetta la prossima occorrenza.
     */
    private function eseguiEvento(Event $event): bool
    {
        // Il mutex preso da qui scade presto anche se il processo muore prima
        // del finally (MINUTI_MUTEX); per il cron vero resta quella pianificata
        $scadenza = $event->expiresAt;
        $event->expiresAt = min($scadenza, self::MINUTI_MUTEX);
        try {
            return $this->avviaEvento($event);
        } finally {
            $event->expiresAt = $scadenza;
        }
    }

    private function avviaEvento(Event $event): bool
    {
        if ($event instanceof CallbackEvent) {
            Cache::forever(self::chiaveUltimoGiro($event), now()->getTimestamp());
            try {
                // Il mutex withoutOverlapping lo gestisce Event::run
                $event->run(app());

                return ! $event->skippedBecauseOverlapping;
            } catch (\Throwable $e) {
                Log::warning('CronDiRiserva: attività fallita', ['attivita' => $this->nome($event), 'error' => $e->getMessage()]);

                return false;
            }
        }

        $comando = $this->comando($event);
        if ($comando === null || $comando === []) {
            // Comando di sistema (exec): mai dal web
            return false;
        }

        // Il cron è ripartito e la sta eseguendo proprio ora
        if ($event->withoutOverlapping && ! $event->mutex->create($event)) {
            return false;
        }

        Cache::forever(self::chiaveUltimoGiro($event), now()->getTimestamp());
        try {
            $nome = array_shift($comando);
            Artisan::call($nome, $this->parametri($nome, $comando));

            return true;
        } catch (\Throwable $e) {
            Log::warning('CronDiRiserva: attività fallita', ['attivita' => $this->nome($event), 'error' => $e->getMessage()]);

            return false;
        } finally {
            if ($event->withoutOverlapping) {
                $event->mutex->forget($event);
            }
        }
    }

    /**
     * Nome e argomenti di un comando artisan pianificato, già divisi;
     * null per i callback e i comandi di sistema.
     *
     * @return list<string>|null
     */
    private function comando(Event $event): ?array
    {
        if ($event instanceof CallbackEvent) {
            return null;
        }

        $prefisso = ConsoleApplication::formatCommandString('');
        $riga = (string) $event->command;
        if (! str_starts_with($riga, $prefisso)) {
            return null;
        }

        return self::dividi(substr($riga, strlen($prefisso)));
    }

    /**
     * Divide la riga come farebbe la shell. Schedule::command quota i valori
     * con escapeshellarg ('App\Models\X'): StringInput di Symfony toglierebbe
     * le barre rovesciate dai nomi di classe (model:prune --model=...).
     *
     * @return list<string>
     */
    public static function dividi(string $riga): array
    {
        $parti = [];
        $corrente = '';
        $inParte = false;
        $lunghezza = strlen($riga);

        for ($i = 0; $i < $lunghezza; $i++) {
            $c = $riga[$i];
            if ($c === "'") {
                $fine = strpos($riga, "'", $i + 1);
                $fine = $fine === false ? $lunghezza : $fine;
                $corrente .= substr($riga, $i + 1, $fine - $i - 1);
                $i = $fine;
                $inParte = true;
            } elseif ($c === '"') {
                for ($i++; $i < $lunghezza && $riga[$i] !== '"'; $i++) {
                    if ($riga[$i] === '\\' && $i + 1 < $lunghezza && in_array($riga[$i + 1], ['"', '\\', '$', '`'], true)) {
                        $i++;
                    }
                    $corrente .= $riga[$i];
                }
                $inParte = true;
            } elseif ($c === '\\' && $i + 1 < $lunghezza) {
                $corrente .= $riga[++$i];
                $inParte = true;
            } elseif (ctype_space($c)) {
                if ($inParte) {
                    $parti[] = $corrente;
                    $corrente = '';
                    $inParte = false;
                }
            } else {
                $corrente .= $c;
                $inParte = true;
            }
        }
        if ($inParte) {
            $parti[] = $corrente;
        }

        return $parti;
    }

    /**
     * Da argomenti divisi ai parametri di Artisan::call: gli argomenti
     * posizionali prendono il nome dalla definizione del comando, le opzioni
     * ripetute diventano array.
     *
     * @param  list<string>  $argomenti
     * @return array<string, mixed>
     */
    private function parametri(string $comando, array $argomenti): array
    {
        $definizione = (Artisan::all()[$comando] ?? null)?->getNativeDefinition();
        $posizionali = array_values($definizione?->getArguments() ?? []);
        $parametri = [];
        $indice = 0;

        foreach ($argomenti as $argomento) {
            if (! str_starts_with($argomento, '-')) {
                $definito = $posizionali[min($indice, max(count($posizionali) - 1, 0))] ?? null;
                if ($definito === null) {
                    continue;
                }
                $indice++;
                if ($definito->isArray()) {
                    $parametri[$definito->getName()][] = $argomento;
                } else {
                    $parametri[$definito->getName()] = $argomento;
                }

                continue;
            }

            [$opzione, $valore] = str_contains($argomento, '=') ? explode('=', $argomento, 2) : [$argomento, true];
            $nomeOpzione = ltrim($opzione, '-');
            if ($definizione?->hasOption($nomeOpzione) && $definizione->getOption($nomeOpzione)->isArray()) {
                $parametri[$opzione] = [...(array) ($parametri[$opzione] ?? []), $valore];
            } elseif (array_key_exists($opzione, $parametri)) {
                $parametri[$opzione] = [...(array) $parametri[$opzione], $valore];
            } else {
                $parametri[$opzione] = $valore;
            }
        }

        return $parametri;
    }

    private function nome(Event $event): string
    {
        return $event instanceof CallbackEvent
            ? ($event->description ?? 'callback')
            : implode(' ', $this->comando($event) ?? [(string) $event->command]);
    }
}
