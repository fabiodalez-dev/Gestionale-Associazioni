<?php

use App\Console\Commands\LogPulisci;
use App\Jobs\ConsegnaWebhook;
use App\Models\AzioneEsternaChiamata;
use App\Models\EsecuzioneBackup;
use App\Models\Importazione;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaRecesso;
use App\Models\RichiestaRegistrazione;
use App\Models\WebhookConsegna;
use App\Services\Importazioni\ImportSociABlocchi;
use App\Services\Pdf\PdfABlocchi;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Spatie\Health\Commands\DispatchQueueCheckJobsCommand;
use Spatie\Health\Commands\RunHealthChecksCommand;
use Spatie\Health\Commands\ScheduleCheckHeartbeatCommand;
use Spatie\ScheduleMonitor\Models\MonitoredScheduledTaskLogItem;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Modulo email — schedulazione (ex cron legacy)
|--------------------------------------------------------------------------
*/
// Prima della coda: quello che accoda parte nello stesso giro
Schedule::command('comunicazioni:invia-programmate')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('emails:process-queue')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Dominio di posta: solo per chi l'ha già controllato almeno una volta, una volta al mese
Schedule::command('email:controlla-domini')
    ->dailyAt('06:20')
    ->withoutOverlapping();

Schedule::command('emails:send-reminders')
    ->dailyAt('08:00')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Modulo documenti-verbali-scadenze — promemoria scadenze (estensione §6.3)
|--------------------------------------------------------------------------
*/
Schedule::command('scadenze:invia-promemoria')
    ->dailyAt('07:30')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Backup pianificati (spatie/laravel-backup) — miglioramento n. 17
|--------------------------------------------------------------------------
*/
Schedule::command('backup:clean')
    ->when(fn (): bool => config('backup.pianificato_attivo'))
    ->dailyAt('01:30')
    ->withoutOverlapping();

// --isolated: mai due backup insieme, usano la stessa cartella temporanea
Schedule::command('backup:run --isolated')
    ->when(fn (): bool => config('backup.pianificato_attivo'))
    ->dailyAt('02:00')
    ->withoutOverlapping();

// Backup chiesto dalla pagina: il comando parte solo se ce n'è uno in attesa.
// rescue: prima della migration la tabella non c'è, e il cron non deve fermarsi
Schedule::command('backup:richiesto')
    ->everyMinute()
    ->when(fn (): bool => rescue(fn (): bool => EsecuzioneBackup::query()->where('stato', EsecuzioneBackup::IN_CODA)->exists(), false, false))
    ->withoutOverlapping(360);

// Copia fuori dal server dei backup appena fatti: separata, così un errore qui non tocca il backup
Schedule::command('backup:copia-fuori')
    ->everyTenMinutes()
    ->when(fn (): bool => rescue(fn (): bool => EsecuzioneBackup::query()->where('copia_stato', EsecuzioneBackup::IN_CODA)->exists(), false, false))
    ->withoutOverlapping(360);

Schedule::command('backup:monitor')
    ->when(fn (): bool => config('backup.pianificato_attivo'))
    ->dailyAt('03:00')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Coda Laravel (jobs asincroni) — miglioramento n. 18
|--------------------------------------------------------------------------
|
| Il worker gira in modo continuativo via supervisor o dal cron: qui le
| consegne dei webhook, che hanno una coda loro, e la potatura.
|
| I job falliti non si rilanciano da soli (#414): le email si riprovano nei
| minuti dopo (RitentativiEmail), quello che resta lo decide una persona dalla
| pagina «Job falliti». Un rilancio notturno di tutto spedirebbe link scaduti
| e avvisi vecchi di giorni.
|
*/

// Una coda a parte: un server lento non deve far aspettare email e codici. Da
// qui, così chi aggiorna non deve toccare il comando del proprio worker
Schedule::command('queue:work --queue='.ConsegnaWebhook::CODA.' --stop-when-empty --max-time=50')
    ->everyMinute()
    ->when(fn (): bool => ! in_array(config('queue.default'), ['sync', 'null'], true) && rescue(fn (): bool => Queue::size(ConsegnaWebhook::CODA) > 0, false, false))
    ->withoutOverlapping(5)
    ->runInBackground();

// Chi aggiorna copiando i file: i plugin accesi si riprovano e ripartono da soli
Schedule::command('plugin:verifica')
    ->everyTenMinutes()
    ->when(fn (): bool => is_file((string) config('plugin.stato')))
    ->withoutOverlapping();

// I failed_jobs più vecchi di 7 giorni vengono eliminati (restano tracciati
// nei log applicativi). La durata sta in LogPulisci con le
// altre regole di conservazione (#70): failed_jobs non ha uno stato
// "risolto", retry ed elimina tolgono già la riga.
Schedule::command('queue:prune-failed', ['--hours' => LogPulisci::ORE_JOB_FALLITI])
    ->daily()
    ->withoutOverlapping();

Schedule::command('queue:prune-batches', ['--hours' => 168])
    ->daily()
    ->withoutOverlapping();

// Link per la password scaduti e mai usati: nella tabella c'è l'email in chiaro,
// anche quella di prima se nel frattempo è cambiata. La tabella è una sola per
// tutti gli accessi: si usa la scadenza più lunga
Schedule::command('auth:clear-resets', [config('auth.passwords.utenti.expire') >= config('auth.passwords.accounts.expire') ? 'utenti' : 'accounts'])
    ->daily()
    ->withoutOverlapping();

// Chiavi dell'API scadute da più di un giorno
Schedule::command('token:pulisci')
    ->daily()
    ->withoutOverlapping();

// Richieste di iscrizione delle associazioni mai confermate via email (7 giorni)
// e iscrizioni da ospite non confermate (48 ore); storico importazioni
// con le righe scartate dei file (dati personali) dopo 12 mesi; dimissioni
// online mai confermate dal link (un giorno); registro delle azioni esterne
// (90 giorni)
Schedule::command('model:prune', ['--model' => [RichiestaRegistrazione::class, IscrizioneDaConfermare::class, Importazione::class, WebhookConsegna::class, RichiestaRecesso::class, EsecuzioneBackup::class, AzioneEsternaChiamata::class]])
    ->daily()
    ->withoutOverlapping();

// PDF massivi a blocchi (#58): file temporanei rimasti da risposte interrotte
Artisan::command('pdf:pulisci-temporanei', function (PdfABlocchi $pdf): void {
    $this->info('Cartelle temporanee cancellate: '.$pdf->pulisciTemporanei());
})->purpose('Cancella i PDF temporanei a blocchi più vecchi di 24 ore');

Schedule::command('pdf:pulisci-temporanei')
    ->daily()
    ->withoutOverlapping();

// Import soci a blocchi (#57) abbandonati a metà: si chiudono come
// interrotti e il file caricato (dati personali) viene cancellato
Artisan::command('importazioni:chiudi-abbandonate', function (ImportSociABlocchi $blocchi): void {
    $this->info('Import interrotti: '.$blocchi->chiudiAbbandonate());
})->purpose('Interrompe gli import soci a blocchi fermi da più di 48 ore e ne cancella il file');

Schedule::command('importazioni:chiudi-abbandonate')
    ->hourly()
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Health check (spatie/laravel-health) — miglioramento n. 20
|--------------------------------------------------------------------------
|
| health:check esegue i check registrati in AppServiceProvider e salva i
| risultati (consultabili su /health). I due heartbeat alimentano
| rispettivamente il QueueCheck e lo ScheduleCheck.
|
*/
Schedule::command(RunHealthChecksCommand::class)
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command(DispatchQueueCheckJobsCommand::class)
    ->everyMinute();

Schedule::command(ScheduleCheckHeartbeatCommand::class)
    ->everyMinute();

/*
|--------------------------------------------------------------------------
| Monitoraggio scheduler (spatie/laravel-schedule-monitor) — migl. n. 19
|--------------------------------------------------------------------------
|
| sync registra in tabella i task pianificati (da rilanciare anche a ogni
| deploy); il prune elimina i log item più vecchi di 30 giorni
| (config/schedule-monitor.php → delete_log_items_older_than_days).
|
*/
Schedule::command('schedule-monitor:sync')
    ->dailyAt('04:00')
    ->withoutOverlapping();

Schedule::command('model:prune', [
    '--model' => [MonitoredScheduledTaskLogItem::class],
])
    ->dailyAt('04:10')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Pulizia activity log (spatie/laravel-activitylog) — audit trail
|--------------------------------------------------------------------------
|
| Elimina le attività più vecchie della durata scelta da ogni associazione nel
| registro modifiche (RegistroSettings, 365 giorni in partenza); ciò che non è
| di nessuna associazione segue config('activitylog.clean_after_days').
|
*/
Schedule::command('activitylog:clean --force')
    ->dailyAt('04:30')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Conservazione dei log e dei file temporanei (#70)
|--------------------------------------------------------------------------
|
| log:pulisci cancella email_log oltre 12 mesi (i totali restano in
| email_log_conteggi), i tentativi di accesso falliti oltre 90 giorni e i
| file temporanei di import ed export oltre 7 giorni. Durate in LogPulisci,
| riportate nell'informativa predefinita. Non tocca activity_log.
|
*/
Schedule::command('log:pulisci')
    ->dailyAt('03:45')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Modulo prenotazioni — scadenze pagamento e promemoria eventi
|--------------------------------------------------------------------------
|
| gestisci-scadenze: ogni minuto marca 'scaduta' le in_attesa_pagamento
| oltre finestra e promuove la lista d'attesa (mutex per-evento nel
| PrenotazioneService). promemoria-eventi: ogni giorno alle 08:30 invia
| il promemoria alle confermate con evento tra 24h e 48h (finestra di
| 24h + run giornaliero = un solo invio per prenotazione).
|
*/
Schedule::command('prenotazioni:gestisci-scadenze')
    ->everyMinute()
    ->withoutOverlapping();

// Ora italiana come quella degli eventi: al cambio dell'ora le finestre restano attaccate
Schedule::command('prenotazioni:promemoria-eventi')
    ->dailyAt('08:30')
    ->timezone('Europe/Rome')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Vita sociale — moduli rinnovi, eventi-vita, anagrafica-pro
|--------------------------------------------------------------------------
|
| rinnovi:promemoria (funz. 3): promemoria multi-step -30/-15/-3 giorni
| dalla scadenza tessera, step configurabili per tenant, dedup su
| promemoria_inviati. eventi:invia-feedback (funz. 11): il giorno dopo
| l'evento invia ai partecipanti con check-in il link firmato al form di
| valutazione. documenti:promemoria-scadenze (funz. 23): digest per i
| documenti socio in scadenza (-30 giorni), dedup su promemoria_inviati.
|
*/
Schedule::command('rinnovi:promemoria')
    ->dailyAt('07:00')
    ->withoutOverlapping();

Schedule::command('documenti:promemoria-scadenze')
    ->dailyAt('07:45')
    ->withoutOverlapping();

// Modalità ASD/SSD (issue #83): carnet con la scadenza passata → scaduti
Schedule::command('carnet:aggiorna-stati')
    ->dailyAt('06:30')
    ->withoutOverlapping();

Schedule::command('eventi:invia-feedback')
    ->dailyAt('10:00')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Gestione 2 — moduli operatività, comunicazione, piattaforma
|--------------------------------------------------------------------------
|
| attivita:promemoria (f.4): email all'assegnatario per le attività admin
| aperte in scadenza oggi (anti-duplicazione via activitylog, rieseguibile).
| compleanni:auguri (f.9): auguri ai soci attivi che compiono gli anni oggi,
| solo per i tenant con auguri_automatici attivo (dedup su
| promemoria_inviati, tipo 'compleanno'). cestino:svuota (f.24): elimina
| definitivamente i soft-deleted di soci/eventi/documenti/verbali più
| vecchi di 90 giorni — basta il passaggio settimanale.
|
*/
Schedule::command('attivita:promemoria')
    ->dailyAt('07:15')
    ->withoutOverlapping();

Schedule::command('compleanni:auguri')
    ->dailyAt('08:15')
    ->withoutOverlapping();

Schedule::command('cestino:svuota')
    ->weeklyOn(1, '05:00')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Organizzazione 3 — volontari/turni, spazi/risorse, riunioni/adempimenti
|--------------------------------------------------------------------------
|
| turni:promemoria (f.6): il giorno prima del turno invia l'email ai
| volontari confermati, con tracking in promemoria_inviati tipo 'turno'.
| Run giornaliero alle 17:00 (i turni si pianificano il giorno per il
| successivo: invio una volta sola per turno grazie al dedup).
| prestiti:promemoria (f.10): promemoria di ritardo per i prestiti
| attrezzature non restituiti oltre la restituzione_prevista; run alle
| 09:00. adempimenti:promemoria (f.20): promemoria mensile degli
| adempimenti ricorrenti in scadenza nel mese; gira il primo giorno del
| mese alle 08:00 (il comando usa di default il mese corrente).
|
*/
Schedule::command('turni:promemoria')
    ->dailyAt('17:00')
    ->withoutOverlapping();

// Passaggi in auto: via, con i telefoni, una settimana dopo l'evento
Schedule::command('passaggi:pulisci')
    ->dailyAt('03:50')
    ->withoutOverlapping();

// Annunci programmati: appena si vedono, lo sanno anche i programmi collegati
Schedule::command('annunci:webhook')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Contatti di emergenza delle uscite: via una settimana dopo l'evento
Schedule::command('emergenza:pulisci')
    ->dailyAt('03:55')
    ->withoutOverlapping();

// Appuntamenti con la segreteria: il giorno prima
Schedule::command('appuntamenti:promemoria')
    ->dailyAt('16:30')
    ->withoutOverlapping();

Schedule::command('prestiti:promemoria')
    ->dailyAt('09:00')
    ->withoutOverlapping();

// Accessi con una data di fine: avviso agli amministratori una settimana prima
Schedule::command('accessi:avvisa-scadenza')
    ->dailyAt('07:05')
    ->withoutOverlapping();

// Movimenti ricorrenti: prepara le date di oggi e quelle perse
Schedule::command('movimenti:ricorrenti')
    ->dailyAt('05:30')
    ->withoutOverlapping();

// Corsi: posti presi online e non pagati entro il termine
Schedule::command('corsi:libera-posti')
    ->hourlyAt(35)
    ->withoutOverlapping();

// Spazi: prenotazioni dei soci non pagate in tempo e promemoria
Schedule::command('spazi:prenotazioni')
    ->hourlyAt(50)
    ->withoutOverlapping();

// Archivi completi dell'associazione: si scaricano per un giorno
Schedule::command('esportazioni:pulisci')
    ->hourlyAt(25)
    ->withoutOverlapping();

// Dati oltre il tempo di conservazione: solo un avviso, decide una persona
Schedule::command('privacy:controlla-conservazione')
    ->monthlyOn(1, '04:20')
    ->withoutOverlapping();

// Risposte ai moduli online oltre il tempo scelto
Schedule::command('moduli:cancella-risposte')
    ->dailyAt('03:50')
    ->withoutOverlapping();

// Infortuni chiusi da più di dieci anni
Schedule::command('infortuni:cancella-vecchi')
    ->dailyAt('03:45')
    ->withoutOverlapping();

// Schede dei minori che non servono più
Schedule::command('minori:cancella-schede')
    ->dailyAt('03:40')
    ->withoutOverlapping();

// Abilitazioni che scadono tra 60 e tra 30 giorni
Schedule::command('abilitazioni:promemoria')
    ->dailyAt('07:50')
    ->withoutOverlapping();

// Convocazioni senza risposta
Schedule::command('convocazioni:promemoria')
    ->dailyAt('09:10')
    ->withoutOverlapping();

// Testi da leggere: promemoria dopo 30 giorni, solo se scelto all'invio
Schedule::command('prese-visione:promemoria')
    ->dailyAt('09:20')
    ->withoutOverlapping();

// La notifica di Satispay può perdersi: i pagamenti aperti si rileggono
Schedule::command('satispay:ricontrolla')
    ->everyTenMinutes()
    ->withoutOverlapping();

// Rimborsi online accettati dal gateway ma non conclusi, o senza risposta
Schedule::command('rimborsi:controlla')
    ->hourlyAt(35)
    ->withoutOverlapping();

// Commissioni dei pagamenti online: Stripe le comunica poco dopo l'incasso
Schedule::command('pagamenti:commissioni')
    ->hourlyAt(20)
    ->withoutOverlapping();

Schedule::command('adempimenti:promemoria')
    ->monthlyOn(1, '08:00')
    ->withoutOverlapping();

// Domande di iscrizione vicine al termine per decidere
Schedule::command('iscrizioni:promemoria')
    ->dailyAt('08:20')
    ->withoutOverlapping();

// Riepilogo settimanale: ogni giorno, a chi ha scelto quel giorno
Schedule::command('riepilogo:settimanale')
    ->dailyAt('07:20')
    ->withoutOverlapping();

// Discussioni tra soci (issue #13): riepilogo giornaliero dei nuovi messaggi
Schedule::command('discussioni:riepilogo')
    ->dailyAt('18:00')
    ->withoutOverlapping();

// Elezioni (issue #9): email ai soci all'apertura delle candidature
Schedule::command('elezioni:avvisa-candidature')
    ->dailyAt('08:15')
    ->withoutOverlapping();

// Conflitti di interesse (issue #11): promemoria mensile ai titolari di cariche
Schedule::command('conflitti:promemoria-dichiarazioni')
    ->monthlyOn(1, '08:30')
    ->withoutOverlapping();

/*
| Archivi dei dati personali (GDPR): cancella quelli più vecchi di
| personal-data-export.delete_after_days.
*/
Schedule::command('personal-data-export:clean')
    ->dailyAt('03:30')
    ->withoutOverlapping();

/*
| Registro presenze in sede (issue #52): dopo 365 giorni le presenze perdono
| socio e dati dell'ospite e restano solo per le statistiche.
*/
Schedule::command('presenze:anonimizza')
    ->dailyAt('03:45')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Tessere — vincolo una tessera non annullata per socio e anno (issue #21)
|--------------------------------------------------------------------------
|
| Se la migration l'ha rinviato per tessere doppie già presenti, viene
| aggiunto appena i doppioni sono stati sistemati: qui ogni notte (DDL e
| riallineamento della colonna su tutta la tabella) e, per il solo socio
| toccato, al salvataggio di una tessera. La pagina Tessere elenca soltanto
| i doppioni, in sola lettura.
|
*/
Schedule::command('tessere:applica-vincolo-anno')
    ->dailyAt('04:15')
    ->withoutOverlapping();

// Integrità dei dati (issue #67): solo rilevazione, dopo il vincolo delle
// tessere; il riepilogo lo legge il check di salute IntegritaDatiCheck
Schedule::command('integrita:verifica')
    ->dailyAt('04:30')
    ->withoutOverlapping();
