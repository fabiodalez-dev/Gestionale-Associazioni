<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Accesso\AccessiEsterni;
use App\Services\Accesso\ClienteOidc;
use App\Services\Accesso\SoloSso;
use App\Services\Installer\InstallerService;
use App\Services\Sistema\EnvEditor;
use App\Support\LimiteAccessi;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Pagina "Impostazioni di sistema" (/impostazioni-sistema) — SOLO super_admin.
 * Modifica il file .env: applicazione, email SMTP di sistema, sicurezza accessi,
 * database, backup e aggiornamenti. Le sezioni sono descritte da sezioni().
 */
class ImpostazioniSistemaController extends Controller
{
    use ConfermaIdentita;

    public function __construct(private readonly EnvEditor $env, private readonly SoloSso $soloSso, private readonly AccessiEsterni $accessi) {}

    public function index(Request $request, ?string $sezione = null): View
    {
        $this->soloSuperAdmin($request);

        $sezioni = $this->sezioni();
        $utente = $request->user();
        $sezione = $sezione !== null && (isset($sezioni[$sezione]) || $sezione === 'sistema') ? $sezione : 'generale';
        $inContainer = filled(config('update.immagine'));

        return view('impostazioni-sistema.index', [
            'sezioni' => $sezioni,
            'attiva' => $sezione,
            // In un container la configurazione arriva dalle variabili d'ambiente, senza .env
            'valori' => $this->env->read() + ($inContainer ? getenv() : []),
            'inContainer' => $inContainer,
            'scrivibile' => $this->env->isWritable(),
            'avvisi' => $this->avvisi($sezione),
            'daProvare' => $sezione === 'sicurezza' && ! SoloSso::attivo() && $utente instanceof Utente ? $this->soloSso->daProvare($request, $utente) : null,
            'info' => $sezione === 'sistema' ? $this->infoSistema() : [],
        ]);
    }

    public function update(Request $request, string $sezione): RedirectResponse
    {
        $this->soloSuperAdmin($request);

        $sezioni = $this->sezioni();
        abort_unless(isset($sezioni[$sezione]), 404);
        $campi = $sezioni[$sezione]['campi'];

        $dati = $request->validate(
            collect($campi)->mapWithKeys(fn (array $c, string $k) => [$k => $c['rules']])->all(),
            [],
            collect($campi)->mapWithKeys(fn (array $c, string $k) => [$k => $c['label']])->all(),
        );

        $modifiche = $this->modificheDaInput($campi, $dati, $request);

        // Segreti generabili (password dei backup): se richiesto e il campo
        // resta vuoto, si genera un valore casuale da mostrare una sola volta
        $generati = [];
        foreach ($campi as $chiave => $campo) {
            if (! empty($campo['generabile']) && $request->boolean($chiave.'_genera') && ($modifiche[$chiave] ?? '') === '') {
                $modifiche[$chiave] = InstallerService::nuovaPasswordBackup();
                $generati[] = ['label' => (string) $campo['label'], 'chiave' => $chiave, 'valore' => $modifiche[$chiave]];
            }
        }

        /** @var Utente $utente */
        $utente = $request->user();
        $problema = $this->soloSso->problema($request, $utente, $modifiche);
        if ($problema !== null) {
            return back()->withInput($request->except($this->daNonRiproporre($campi)))->with('error', $problema.' La configurazione NON è stata salvata.');
        }

        // Dopo i controlli, per non bruciare un codice su un errore di compilazione,
        // ma prima di collegarsi al database scritto nel modulo (#386)
        $this->confermaPrivilegi($request, $utente);

        if ($sezione === 'database') {
            $errore = $this->verificaDatabase($modifiche);
            if ($errore !== null) {
                return back()->withInput($request->except($this->daNonRiproporre($campi)))->with('error', $errore.' La configurazione NON è stata salvata.');
            }
        }

        $cambiate = $this->chiaviCambiate($campi, $modifiche);

        try {
            $this->env->write($modifiche);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withInput($request->except($this->daNonRiproporre($campi)))->with('error', $e->getMessage());
        }

        $soloSso = isset($modifiche['AUTH_SOLO_SSO']) ? $modifiche['AUTH_SOLO_SSO'] === 'true' : SoloSso::attivo();
        if ($soloSso !== SoloSso::attivo()) {
            $soloSso ? $this->soloSso->acceso($utente) : $this->soloSso->spento($utente);
        }

        if ($cambiate !== []) {
            activity('sicurezza')->causedBy($utente)
                ->withProperties(['sezione' => $sezione, 'chiavi' => $cambiate])
                ->log('Impostazioni di sistema modificate');
        }

        if ($generati !== []) {
            activity('sicurezza')->causedBy($request->user())
                ->withProperties(['chiavi' => array_column($generati, 'chiave')])
                ->log('Generata la password degli archivi di backup');
        }

        return redirect()
            ->route('impostazioni-sistema.index', ['sezione' => $sezione])
            ->with('success', $sezioni[$sezione]['titolo'].': impostazioni salvate.')
            ->with('segreti_generati', $generati);
    }

    /**
     * Invia un'email di prova con i valori del form (anche non ancora salvati),
     * o con quelli in uso se la pagina è in sola lettura.
     */
    public function testEmail(Request $request): RedirectResponse
    {
        $this->soloSuperAdmin($request);

        if (! $this->env->isWritable()) {
            $dati = $request->validate(['test_destinatario' => ['required', 'email']]);
            $metodo = (string) config('mail.default');

            return $this->provaEmail(
                ['timeout' => 15] + (array) config('mail.mailers.'.$metodo),
                [(string) config('mail.from.address'), (string) config('mail.from.name')],
                $dati['test_destinatario'],
                $dati,
                self::notaMailer($metodo),
            );
        }

        $campi = $this->sezioni()['email']['campi'];
        $dati = $request->validate(
            collect($campi)->mapWithKeys(fn (array $c, string $k) => [$k => $c['rules']])->all() + ['test_destinatario' => ['required', 'email']],
        );
        $this->segretoSoloAlSuoServer($campi, $request, 'MAIL_PASSWORD', ['MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME']);
        $cfg = $this->modificheDaInput($campi, $dati, $request);

        return $this->provaEmail([
            'transport' => $cfg['MAIL_MAILER'],
            'scheme' => $cfg['MAIL_SCHEME'] !== '' ? $cfg['MAIL_SCHEME'] : null,
            'host' => $cfg['MAIL_HOST'],
            'port' => (int) $cfg['MAIL_PORT'],
            'username' => $cfg['MAIL_USERNAME'] !== '' ? $cfg['MAIL_USERNAME'] : null,
            'password' => $cfg['MAIL_PASSWORD'] !== '' ? $cfg['MAIL_PASSWORD'] : null,
            'timeout' => 15,
            'path' => '/usr/sbin/sendmail -bs -i',
            'channel' => config('logging.default'),
        ], [$cfg['MAIL_FROM_ADDRESS'], $cfg['MAIL_FROM_NAME']], $dati['test_destinatario'], $request->except($this->daNonRiproporre($campi)), self::notaMailer($cfg['MAIL_MAILER']).' Ricordati di salvare la configurazione.');
    }

    private static function notaMailer(string $metodo): string
    {
        return $metodo === 'log' ? ' Con il mailer "log" non parte davvero: finisce nel log, e solo se il livello di log è «debug».' : '';
    }

    /**
     * @param  array<string, mixed>  $mailer
     * @param  array{string, string}  $mittente  indirizzo e nome
     * @param  array<string, mixed>  $daRiproporre
     */
    private function provaEmail(array $mailer, array $mittente, string $destinatario, array $daRiproporre, string $nota): RedirectResponse
    {
        try {
            Mail::build($mailer)->raw(
                "Questa è un'email di prova inviata dalle Impostazioni di sistema di ".config('app.name').".\n\nSe la ricevi, la configurazione SMTP funziona.",
                function ($message) use ($mittente, $destinatario): void {
                    $message->from($mittente[0], $mittente[1])
                        ->to($destinatario)
                        ->subject('Email di prova — '.config('app.name'));
                },
            );
        } catch (Throwable $e) {
            report($e);

            return back()->withInput($daRiproporre)->with('error', 'Invio di prova fallito: '.$e->getMessage());
        }

        return back()->withInput($daRiproporre)->with('success', 'Email di prova inviata a '.$destinatario.'.'.$nota);
    }

    /**
     * Verifica la connessione al database con i valori del form, senza salvarli.
     */
    /**
     * Esce da tutti i dispositivi: annulla i "Ricordami" di utenti e account e
     * chiude le sessioni aperte (tranne quella di chi esegue l'azione).
     */
    public function revocaAccessi(Request $request): RedirectResponse
    {
        $this->soloSuperAdmin($request);

        $utenti = Utente::query()->whereNotNull('remember_token')->update(['remember_token' => null]);
        $account = Account::query()->withoutGlobalScopes()->whereNotNull('remember_token')->update(['remember_token' => null]);
        $sessioni = 0;
        if (config('session.driver') === 'database') {
            $sessioni = DB::table((string) config('session.table', 'sessions'))->where('id', '!=', $request->session()->getId())->delete();
        }

        // Anche i link pendenti che danno un accesso senza password: token
        // "imposta password" dei soci, inviti degli utenti e token del broker
        // di recupero password (utenti e account)
        $tokenSoci = Socio::allTenants()->withTrashed()
            ->where(fn ($q) => $q->whereNotNull('password_reset_token')->orWhereNotNull('password_reset_expires'))
            ->update(['password_reset_token' => null, 'password_reset_expires' => null]);
        // Inviti con nonce pendente più quelli legacy ancora aperti (nessun
        // invito registrato, utente mai entrato); le righe già chiuse restano
        // fuori dal conteggio
        $inviti = Utente::query()
            ->where(fn ($q) => $q->whereNotNull('invito_token')
                ->orWhere(fn ($q) => $q->whereNull('invito_scade_at')->whereNull('last_login')))
            ->update(Utente::invitoChiuso());
        $tokenBroker = DB::table((string) config('auth.passwords.utenti.table', 'password_reset_tokens'))->delete();

        activity('sicurezza')->causedBy($request->user())->withProperties([
            'ricordami' => $utenti + $account,
            'sessioni' => $sessioni,
            'token_soci' => $tokenSoci,
            'inviti' => $inviti,
            'token_recupero' => $tokenBroker,
        ])->log('Revocati tutti gli accessi ricordati');

        $link = $tokenSoci + $inviti + $tokenBroker;

        return back()->with('success', 'Accessi revocati: '.($utenti + $account).' "Ricordami" annullati'.(config('session.driver') === 'database' ? ', '.$sessioni.' sessioni chiuse' : '').', '.$link.' link di invito o recupero password annullati. Tutti dovranno accedere di nuovo.');
    }

    /**
     * Sblocca chi ha superato i tentativi di accesso (tutti i login).
     */
    public function azzeraTentativi(Request $request): RedirectResponse
    {
        $this->soloSuperAdmin($request);
        LimiteAccessi::azzera();

        activity('sicurezza')->causedBy($request->user())->log('Azzerati i tentativi di accesso');

        return back()->with('success', 'Tentativi di accesso azzerati: chi era bloccato può riprovare subito.');
    }

    public function testDatabase(Request $request): RedirectResponse
    {
        $this->soloSuperAdmin($request);

        // In sola lettura i campi sono spenti e il browser non li manda: si prova la connessione in uso
        if (! $this->env->isWritable()) {
            $inUso = (array) config('database.connections.'.config('database.default'));
            $errore = $this->verificaDatabase([
                'DB_HOST' => (string) ($inUso['host'] ?? ''), 'DB_PORT' => (string) ($inUso['port'] ?? ''), 'DB_DATABASE' => (string) ($inUso['database'] ?? ''),
                'DB_USERNAME' => (string) ($inUso['username'] ?? ''), 'DB_PASSWORD' => (string) ($inUso['password'] ?? ''),
            ]);

            return back()->with($errore === null ? 'success' : 'error', $errore ?? 'Connessione al database riuscita.');
        }

        $campi = $this->sezioni()['database']['campi'];
        $dati = $request->validate(collect($campi)->mapWithKeys(fn (array $c, string $k) => [$k => $c['rules']])->all());
        $this->segretoSoloAlSuoServer($campi, $request, 'DB_PASSWORD', ['DB_HOST', 'DB_PORT', 'DB_USERNAME']);
        $errore = $this->verificaDatabase($this->modificheDaInput($campi, $dati, $request));

        return back()->withInput($request->except($this->daNonRiproporre($campi)))
            ->with($errore === null ? 'success' : 'error', $errore ?? 'Connessione al database riuscita.');
    }

    /**
     * Definizione delle sezioni modificabili: chiave .env => campo del form.
     *
     * @return array<string, array{titolo: string, icona: string, descrizione: string, campi: array<string, array<string, mixed>>}>
     */
    private function sezioni(): array
    {
        $bool = ['nullable', 'boolean'];
        $int = fn (int $min, int $max) => ['required', 'integer', 'min:'.$min, 'max:'.$max];

        return [
            'generale' => [
                'titolo' => 'Generale',
                'icona' => 'bi-sliders',
                'descrizione' => 'Nome, indirizzo pubblico e modalità di esecuzione dell\'applicazione.',
                'campi' => [
                    'APP_NAME' => ['label' => 'Nome applicazione', 'tipo' => 'text', 'rules' => ['required', 'string', 'max:100'], 'default' => 'Gestione Associazioni'],
                    'APP_URL' => ['label' => 'URL pubblico', 'tipo' => 'url', 'rules' => ['required', 'url:http,https', 'max:255'], 'help' => 'Senza slash finale. Si usa nei link delle email (recupero password, inviti, rinnovi).'],
                    'APP_ENV' => ['label' => 'Ambiente', 'tipo' => 'select', 'opzioni' => ['production' => 'Produzione', 'staging' => 'Staging', 'local' => 'Sviluppo locale'], 'rules' => ['required', Rule::in(['production', 'staging', 'local'])], 'default' => 'production'],
                    'APP_DEBUG' => ['label' => 'Modalità debug', 'tipo' => 'bool', 'rules' => $bool, 'help' => 'Mostra i dettagli degli errori. Da tenere SEMPRE spenta in produzione.'],
                    'APP_LOCALE' => ['label' => 'Lingua', 'tipo' => 'select', 'opzioni' => ['it' => 'Italiano', 'en' => 'English'], 'rules' => ['required', Rule::in(['it', 'en'])], 'default' => 'it'],
                    'LOG_LEVEL' => ['label' => 'Livello di log', 'tipo' => 'select', 'opzioni' => ['debug' => 'debug', 'info' => 'info', 'notice' => 'notice', 'warning' => 'warning', 'error' => 'error', 'critical' => 'critical'], 'rules' => ['required', Rule::in(['debug', 'info', 'notice', 'warning', 'error', 'critical'])], 'default' => 'warning', 'help' => 'Per un sito in uso: «warning», cioè avvisi ed errori. «debug» scrive nei file di log molti più dettagli, anche sulle persone: usalo solo mentre cerchi un problema, poi rimetti «warning».'],
                ],
            ],
            'email' => [
                'titolo' => 'Email SMTP',
                'icona' => 'bi-envelope',
                'descrizione' => 'Server di posta di sistema: recupero password degli amministratori, notifiche di piattaforma e associazioni senza un proprio SMTP.',
                'campi' => [
                    'MAIL_MAILER' => ['label' => 'Metodo di invio', 'tipo' => 'select', 'opzioni' => ['smtp' => 'SMTP', 'sendmail' => 'Sendmail del server', 'log' => 'Solo log (nessun invio, per sviluppo)'], 'rules' => ['required', Rule::in(['smtp', 'sendmail', 'log'])], 'default' => 'log'],
                    'MAIL_HOST' => ['label' => 'Host SMTP', 'tipo' => 'text', 'rules' => ['nullable', 'required_if:MAIL_MAILER,smtp', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'], 'placeholder' => 'smtp.tuoprovider.it'],
                    'MAIL_PORT' => ['label' => 'Porta', 'tipo' => 'number', 'rules' => $int(1, 65535), 'default' => '587'],
                    'MAIL_SCHEME' => ['label' => 'Crittografia', 'tipo' => 'select', 'opzioni' => ['' => 'Automatica (STARTTLS se disponibile, porta 587)', 'smtps' => 'SSL/TLS implicito (porta 465)', 'smtp' => 'Nessuna'], 'rules' => ['nullable', Rule::in(['', 'smtp', 'smtps'])]],
                    'MAIL_USERNAME' => ['label' => 'Utente SMTP', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:255']],
                    'MAIL_PASSWORD' => ['label' => 'Password SMTP', 'tipo' => 'password', 'segreto' => true, 'rules' => ['nullable', 'string', 'max:255']],
                    'MAIL_FROM_ADDRESS' => ['label' => 'Email mittente', 'tipo' => 'email', 'rules' => ['required', 'email', 'max:255'], 'placeholder' => 'noreply@tuodominio.it'],
                    'MAIL_FROM_NAME' => ['label' => 'Nome mittente', 'tipo' => 'text', 'rules' => ['required', 'string', 'max:100'], 'default' => 'Gestione Associazioni'],
                ],
            ],
            'sicurezza' => [
                'titolo' => 'Sicurezza accessi',
                'icona' => 'bi-shield-lock',
                'descrizione' => 'Login, "Ricordami", recupero password, robustezza delle password e protezioni dei form.',
                'campi' => [
                    'AUTH_LOGIN_ATTEMPTS' => ['label' => 'Tentativi di login al minuto', 'tipo' => 'number', 'rules' => $int(3, 30), 'default' => '5', 'help' => 'Per combinazione email + IP; superata la soglia il login si blocca per un minuto.'],
                    'AUTH_LOCKOUT_MINUTES' => ['label' => 'Durata del blocco dopo troppi tentativi (minuti)', 'tipo' => 'number', 'rules' => $int(1, 1440), 'default' => '1', 'help' => 'Vale per pannello, area soci e sito pubblico.'],
                    'AUTH_REMEMBER_DAYS' => ['label' => 'Durata "Ricordami" (giorni)', 'tipo' => 'number', 'rules' => $int(0, 365), 'default' => '30', 'help' => 'Vale per il pannello e per gli account del sito pubblico. Con 0 la casella sparisce e non vale più nemmeno per chi l\'aveva scelta: tutti rientrano quando la sessione scade.'],
                    'AUTH_RESET_MINUTES' => ['label' => 'Validità link di recupero (minuti)', 'tipo' => 'number', 'rules' => $int(5, 1440), 'default' => '60'],
                    'ZXCVBN_MIN_SCORE' => ['label' => 'Robustezza minima delle password', 'tipo' => 'select', 'opzioni' => ['2' => '2 — sufficiente', '3' => '3 — buona (consigliata)', '4' => '4 — molto alta'], 'rules' => ['required', Rule::in(['2', '3', '4'])], 'default' => '3', 'help' => 'Punteggio zxcvbn richiesto per amministratori, soci e account pubblici.'],
                    'SESSION_LIFETIME' => ['label' => 'Scadenza sessione per inattività (minuti)', 'tipo' => 'number', 'rules' => $int(5, 10080), 'default' => '120', 'help' => 'Vale per amministratori, operatori, soci e account del sito. Le pagine lasciate aperte avvisano poco prima e poi tornano al login. Chi ha scelto «Ricordami» rientra da solo: per non fare eccezioni metti 0 qui sopra.'],
                    'SESSION_EXPIRE_ON_CLOSE' => ['label' => 'Chiudi la sessione alla chiusura del browser', 'tipo' => 'bool', 'rules' => $bool, 'help' => 'Non vale per chi ha scelto «Ricordami». I browser che riaprono le schede di prima possono tenere aperta anche la sessione.'],
                    'SESSION_ENCRYPT' => ['label' => 'Cifra i dati di sessione', 'tipo' => 'bool', 'rules' => $bool],
                    'HONEYPOT_ENABLED' => ['label' => 'Protezione antispam (honeypot) sui form pubblici', 'tipo' => 'bool', 'rules' => $bool, 'default' => 'true'],
                    'CSP_ENABLED' => ['label' => 'Content Security Policy', 'tipo' => 'bool', 'rules' => $bool, 'default' => 'true'],
                    'AUTH_SOLO_SSO' => ['label' => 'Solo SSO: il pannello si apre solo con Google o OpenID Connect', 'tipo' => 'bool', 'rules' => $bool, 'help' => 'La password non vale più per nessuno, super admin compresi, e chi è entrato con la password deve rientrare. L\'area soci e gli account del sito non cambiano. Le azioni più delicate chiedono di rifare l\'accesso e il codice di verifica; con Google, che non lo permette, solo il codice. Chi viene sospeso sul provider non può più entrare, ma una sessione aperta dura finché viene usata e i token API personali fino a 365 giorni: disattivalo anche in «Amministratori». Se il provider smette di funzionare si riapre solo dal server, con «php artisan admin:recupera-accesso --disattiva-solo-sso».'],
                    'AUTH_SOLO_SSO_DIRETTO' => ['label' => 'Con Solo SSO, vai subito al servizio', 'tipo' => 'bool', 'rules' => $bool, 'help' => 'Se il servizio attivo è uno solo, la pagina di accesso prosegue da sola. Resta ferma dopo un\'uscita, alla scadenza della sessione e quando c\'è un messaggio da leggere. Chi arriva da fuori non vede più il link per iscrivere un\'associazione.'],
                    'HSTS_MAX_AGE' => ['label' => 'Solo HTTPS (HSTS): per quanti secondi', 'tipo' => 'number', 'rules' => ['nullable', 'integer', 'min:0', 'max:63072000'], 'placeholder' => 'Spento', 'help' => 'Dopo una visita in HTTPS il browser non apre più il gestionale in HTTP. Vale per tutto il dominio, anche per altri programmi sullo stesso indirizzo, e un certificato scaduto non si può ignorare: prova con 86400 (un giorno), poi 2592000 (30 giorni). Per tornare indietro scrivi 0, non basta svuotare il campo.'],
                    'ACTIVITYLOG_ENABLED' => ['label' => 'Registro attività', 'tipo' => 'bool', 'rules' => $bool, 'default' => 'true'],
                ],
            ],
            'google' => [
                'titolo' => 'Accesso con Google',
                'icona' => 'bi-google',
                'descrizione' => 'Gli operatori con un account Google Workspace possono entrare senza password, dopo averlo collegato dal proprio profilo. Resta spento finché non compili tutti e tre i campi. Nella console di Google Cloud crea un «ID client OAuth» di tipo «Applicazione web» con questo URI di reindirizzamento: '.route('google.ritorno'),
                'campi' => [
                    'GOOGLE_LOGIN_CLIENT_ID' => ['label' => 'ID client', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'], 'placeholder' => '1234-abc.apps.googleusercontent.com'],
                    'GOOGLE_LOGIN_CLIENT_SECRET' => ['label' => 'Client secret', 'tipo' => 'password', 'segreto' => true, 'cifrato' => true, 'rules' => ['nullable', 'string', 'max:255'], 'help' => 'Si salva cifrato: se cambi APP_KEY va inserito di nuovo.'],
                    'GOOGLE_LOGIN_DOMAINS' => ['label' => 'Domini ammessi', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:500', 'regex:/^\s*[a-z0-9\-]+(\.[a-z0-9\-]+)+(\s*,\s*[a-z0-9\-]+(\.[a-z0-9\-]+)+)*\s*$/i'], 'placeholder' => 'associazione.it', 'help' => 'Domini Google Workspace, separati da virgola. Gli account Gmail personali non entrano mai.'],
                ],
            ],
            'oidc' => [
                'titolo' => 'Accesso OpenID Connect (SSO)',
                'icona' => 'bi-shield-lock',
                'descrizione' => 'Gli operatori entrano con l\'account del vostro provider (Keycloak, Authentik, Authelia, Zitadel…), dopo averlo collegato dal proprio profilo. Resta spento finché mancano issuer o ID client. Nel provider registra un\'applicazione web con questo URI di reindirizzamento: '.route('oidc.ritorno').' — Gli ID token vanno firmati con una chiave asimmetrica: su Authentik scegli una «Signing Key». Zitadel non manda l\'email, che qui serve solo a mostrare quale account è collegato: per averla accendi nell\'applicazione i dati dell\'utente nell\'ID token («User Info inside ID Token», nelle versioni recenti «Include user\'s profile info in the ID Token»). Facoltativo: con questo «Back-Channel Logout URI» chi esce dal provider esce subito anche da qui: '.route('oidc.uscita').' — Non tutti i provider avvisano quando si disattiva una persona, e la password resta valida: chi lascia l\'incarico va disattivato anche in «Amministratori».',
                'campi' => [
                    'OIDC_LOGIN_ISSUER' => ['label' => 'Issuer', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:255', 'url:https', 'not_regex:/[?#]/', $this->providerRaggiungibile()], 'placeholder' => 'https://sso.associazione.it/realms/staff', 'help' => 'Copialo com\'è dal provider, compresa la barra finale se c\'è. Per un provider in rete interna scrivi prima il suo host in OIDC_LOGIN_HOST_PRIVATI nel file .env.'],
                    'OIDC_LOGIN_CLIENT_ID' => ['label' => 'ID client', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:255', 'regex:/^[\x21-\x7E]+$/']],
                    'OIDC_LOGIN_CLIENT_SECRET' => ['label' => 'Client secret', 'tipo' => 'password', 'segreto' => true, 'cifrato' => true, 'rules' => ['nullable', 'string', 'max:255'], 'help' => 'Facoltativo: vuoto per un client pubblico, protetto da PKCE. Si salva cifrato: se cambi APP_KEY va inserito di nuovo, e fino ad allora questo accesso è spento.'],
                    'OIDC_LOGIN_NAME' => ['label' => 'Nome sul pulsante', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:40'], 'placeholder' => 'Single Sign-On', 'help' => 'Completa «Accedi con …».'],
                    'OIDC_LOGIN_GROUPS' => ['label' => 'Gruppi ammessi', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:500'], 'placeholder' => 'gestionale-staff, direttivo', 'help' => 'Facoltativo: entra solo chi è in almeno uno di questi gruppi del provider, separati da virgola e scritti uguali, maiuscole comprese (Keycloak, se il mapper ha «Full group path» acceso, li manda con la barra: /gestionale-staff). Vuoto = entrano tutti gli account collegati. Si controlla a ogni accesso: chi esce dal gruppo resta dentro fino alla fine della sessione, e può ancora usare password, Google e token API se li ha. Per togliere tutto subito disattivalo in Amministratori.'],
                    'OIDC_LOGIN_GROUPS_CLAIM' => ['label' => 'Dichiarazione con i gruppi', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:100', 'regex:/^[\x21-\x7E]+$/'], 'placeholder' => 'groups', 'help' => 'Il nome che i gruppi hanno nell\'ID token: un elenco di testi oppure i ruoli di Zitadel. Vuoto = groups. Zitadel: urn:zitadel:iam:org:project:ID-DEL-PROGETTO:roles, con «Assert Roles on Authentication» (nelle versioni recenti «Return user roles during authentication») acceso nel progetto e «User Roles Inside ID Token» nell\'applicazione; conta solo il nome del ruolo, da qualunque organizzazione arrivi.'],
                    'OIDC_LOGIN_SCOPES' => ['label' => 'Scope aggiuntivi', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:200', 'regex:/^[\x21\x23-\x5B\x5D-\x7E]+( [\x21\x23-\x5B\x5D-\x7E]+)*$/'], 'placeholder' => 'groups', 'help' => 'Solo se il provider li chiede per mandare i gruppi, separati da uno spazio. Authentik: profile. Keycloak: niente, se il mapper dei gruppi è sul client. Authelia: groups, con una claims_policy che li metta nell\'ID token. Uno scope che il provider non conosce blocca l\'accesso.'],
                ],
            ],
            'registrazione' => [
                'titolo' => 'Registrazione associazioni',
                'icona' => 'bi-buildings',
                'descrizione' => 'Come entrano nuove associazioni nella piattaforma: le crei solo tu, si iscrivono da sole con la tua approvazione, oppure si iscrivono e sono subito attive.',
                'campi' => [
                    'REGISTRAZIONE_ASSOCIAZIONI' => ['label' => 'Iscrizione delle associazioni', 'tipo' => 'select', 'opzioni' => [
                        'disattivata' => 'Solo il super admin crea le associazioni',
                        'revisione' => 'Iscrizione autonoma con approvazione del super admin',
                        'automatica' => 'Iscrizione autonoma, attiva subito',
                    ], 'rules' => ['required', Rule::in(['disattivata', 'revisione', 'automatica'])], 'default' => 'disattivata', 'help' => 'Il modulo pubblico è all\'indirizzo /registrati; le richieste si gestiscono in Amministrazione → Richieste di iscrizione.'],
                    'REGISTRAZIONE_NOTIFICA_EMAIL' => ['label' => 'Email da avvisare per le nuove richieste', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:500', $this->elencoEmail()], 'placeholder' => 'admin@tuodominio.it', 'help' => 'Separate da virgola. Vuoto = tutti i super admin.'],
                ],
            ],
            'database' => [
                'titolo' => 'Database',
                'icona' => 'bi-database',
                'descrizione' => 'Connessione MySQL/MariaDB. Prima del salvataggio la connessione viene sempre verificata.',
                'campi' => [
                    'DB_HOST' => ['label' => 'Host', 'tipo' => 'text', 'rules' => ['required', 'string', 'max:255'], 'default' => '127.0.0.1'],
                    'DB_PORT' => ['label' => 'Porta', 'tipo' => 'number', 'rules' => $int(1, 65535), 'default' => '3306'],
                    'DB_DATABASE' => ['label' => 'Nome database', 'tipo' => 'text', 'rules' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_$\-]+$/']],
                    'DB_USERNAME' => ['label' => 'Utente', 'tipo' => 'text', 'rules' => ['required', 'string', 'max:255']],
                    'DB_PASSWORD' => ['label' => 'Password', 'tipo' => 'password', 'segreto' => true, 'rules' => ['nullable', 'string', 'max:255']],
                ],
            ],
            'backup' => [
                'titolo' => 'Backup e aggiornamenti',
                'icona' => 'bi-cloud-arrow-down',
                'descrizione' => 'Notifiche di backup, salute e job falliti, cifratura dei backup, accesso a GitHub per gli aggiornamenti in-app.',
                'campi' => [
                    'BACKUP_NOTIFICATION_MAIL' => ['label' => 'Email notifiche backup e salute', 'tipo' => 'email', 'rules' => ['nullable', 'email', 'max:255']],
                    'FAILED_JOB_EMAILS' => ['label' => 'Email avvisi job falliti', 'tipo' => 'text', 'rules' => ['nullable', 'string', 'max:500', $this->elencoEmail()], 'placeholder' => 'admin@tuodominio.it, tecnico@tuodominio.it', 'help' => 'Separate da virgola. Vuoto = email notifiche backup. Al massimo un avviso ogni 15 minuti per tipo di job.'],
                    'FAILED_JOB_MONITOR_ENABLED' => ['label' => 'Avvisi job falliti attivi', 'tipo' => 'bool', 'rules' => $bool, 'default' => 'true'],
                    'BACKUP_ARCHIVE_PASSWORD' => ['label' => 'Password archivi di backup', 'tipo' => 'password', 'segreto' => true, 'generabile' => true, 'rules' => ['nullable', 'string', 'max:255'], 'help' => 'Se impostata, gli zip di backup (che contengono anche il .env con le credenziali) vengono cifrati. Vale per i backup creati da qui in avanti: quelli già esistenti restano come sono. Conservala altrove: senza non potrai ripristinarli.'],
                    'UPDATE_GITHUB_TOKEN' => ['label' => 'Token GitHub', 'tipo' => 'password', 'segreto' => true, 'rules' => ['nullable', 'string', 'max:255'], 'help' => 'Facoltativo: evita il limite di 60 richieste/ora di GitHub nel controllo aggiornamenti.'],
                    'UPDATE_SELF_ENABLED' => ['label' => 'Aggiornamento in-app abilitato', 'tipo' => 'bool', 'rules' => $bool, 'default' => 'true'],
                ],
            ],
        ];
    }

    /**
     * Converte l'input validato nelle modifiche al .env.
     * Booleani come true/false; segreti lasciati vuoti = invariati (salvo "rimuovi").
     *
     * @param  array<string, array<string, mixed>>  $campi
     * @param  array<string, mixed>  $dati
     * @return array<string, string>
     */
    private function modificheDaInput(array $campi, array $dati, Request $request): array
    {
        $attuali = $this->env->read();
        $modifiche = [];

        foreach ($campi as $chiave => $campo) {
            if ($campo['tipo'] === 'bool') {
                $modifiche[$chiave] = $request->boolean($chiave) ? 'true' : 'false';
            } elseif (! empty($campo['segreto'])) {
                $nuovo = (string) ($dati[$chiave] ?? '');
                if ($nuovo !== '' && ! empty($campo['cifrato'])) {
                    $nuovo = Crypt::encryptString($nuovo);
                }
                $modifiche[$chiave] = $request->boolean($chiave.'_rimuovi') ? '' : ($nuovo !== '' ? $nuovo : (string) ($attuali[$chiave] ?? ''));
            } else {
                $valore = trim((string) ($dati[$chiave] ?? ''));
                $modifiche[$chiave] = $chiave === 'APP_URL' ? rtrim($valore, '/') : $valore;
            }
        }

        return $modifiche;
    }

    /**
     * @param  array<string, string>  $cfg
     */
    private function verificaDatabase(array $cfg): ?string
    {
        try {
            $pdo = new PDO(
                'mysql:host='.$cfg['DB_HOST'].';port='.$cfg['DB_PORT'].';dbname='.$cfg['DB_DATABASE'].';charset=utf8mb4',
                $cfg['DB_USERNAME'],
                $cfg['DB_PASSWORD'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5],
            );
            $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'utenti'");
            $haUtenti = $stmt !== false ? (int) $stmt->fetchColumn() : 0;
            if (! $haUtenti) {
                return 'Connessione riuscita, ma il database "'.$cfg['DB_DATABASE'].'" non contiene la tabella utenti: salvandolo non potresti più accedere.';
            }

            return null;
        } catch (PDOException $e) {
            return 'Connessione fallita: '.$e->getMessage();
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $campi
     * @return list<string>
     */
    private function daNonRiproporre(array $campi): array
    {
        return ['password', 'codice', ...array_keys(array_filter($campi, fn (array $c) => ! empty($c['segreto'])))];
    }

    /**
     * Le chiavi che cambiano davvero, per il registro: mai i valori.
     *
     * @param  array<string, array<string, mixed>>  $campi
     * @param  array<string, string>  $modifiche
     * @return list<string>
     */
    private function chiaviCambiate(array $campi, array $modifiche): array
    {
        $attuali = $this->env->read();

        return array_keys(array_filter($modifiche, fn (string $valore, string $chiave): bool => $valore !== $this->attuale($attuali, $campi, $chiave), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Le prove usano la password salvata se il campo resta vuoto: non deve
     * arrivare a un server o a un utente diverso da quello per cui è stata
     * scritta, altrimenti basterebbe una sessione aperta per leggerla (#386).
     *
     * @param  array<string, array<string, mixed>>  $campi
     * @param  list<string>  $destinazione
     */
    private function segretoSoloAlSuoServer(array $campi, Request $request, string $segreto, array $destinazione): void
    {
        $attuali = $this->env->read();
        if ($request->filled($segreto) || $request->boolean($segreto.'_rimuovi') || in_array(strtolower($attuali[$segreto] ?? ''), ['', 'null', '(null)', 'empty', '(empty)'], true)) {
            return;
        }
        foreach ($destinazione as $chiave) {
            if (trim((string) $request->input($chiave)) !== $this->attuale($attuali, $campi, $chiave)) {
                throw ValidationException::withMessages([$segreto => 'Hai cambiato server, porta o utente: per la prova scrivi anche la password.']);
            }
        }
    }

    /**
     * @param  array<string, string>  $attuali
     * @param  array<string, array<string, mixed>>  $campi
     */
    private function attuale(array $attuali, array $campi, string $chiave): string
    {
        $campo = $campi[$chiave];
        $valore = (string) ($attuali[$chiave] ?? $campo['default'] ?? '');

        return $campo['tipo'] === 'bool' ? (filter_var($valore, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false') : $valore;
    }

    /**
     * Problemi di configurazione da segnalare in cima alla pagina.
     *
     * @return list<string>
     */
    private function avvisi(string $sezione): array
    {
        $avvisi = [];
        if (SoloSso::attivo() || in_array($sezione, ['sicurezza', 'google', 'oidc'], true)) {
            $mancano = $this->accessi->attivi() === [] ? 0 : $this->soloSso->senzaCollegamento();
            if ($mancano > 0) {
                $avvisi[] = ($mancano === 1 ? 'Una persona attiva non ha ancora' : $mancano.' persone attive non hanno ancora').' collegato un account per entrare senza password: con «Solo SSO» serve un invito, da «Amministratori».';
            }
        }
        if (config('app.debug') && app()->isProduction()) {
            $avvisi[] = 'La modalità debug è attiva in produzione: gli errori mostrano dettagli interni.';
        }
        if (config('mail.default') === 'log') {
            $avvisi[] = 'Le email non vengono inviate (mailer "log"): configura l\'SMTP di sistema per il recupero password.';
        }
        if (blank(config('backup.backup.password'))) {
            $avvisi[] = 'I backup non sono cifrati e contengono il file .env con le credenziali: genera una password in "Backup e aggiornamenti".';
        }
        if (! str_starts_with((string) config('app.url'), 'https://') && app()->isProduction()) {
            $avvisi[] = 'APP_URL non usa HTTPS: in produzione i link nelle email devono essere https.';
        } elseif (app()->isProduction() && ! request()->isSecure()) {
            $avvisi[] = 'Il sito è in HTTPS ma al gestionale questa richiesta arriva in HTTP: inviti e link di conferma possono non funzionare. Se davanti c\'è un reverse proxy, scrivi il suo indirizzo in TRUSTED_PROXIES nel file .env.';
        }
        if (config('trustedproxy.scartati') !== []) {
            $avvisi[] = 'TRUSTED_PROXIES contiene voci non valide, che non vengono usate: '.implode(', ', (array) config('trustedproxy.scartati')).'. Servono indirizzi o reti precise, senza «*».';
        }

        return $avvisi;
    }

    /**
     * @return array<string, mixed>
     */
    private function infoSistema(): array
    {
        $dbVersione = '';
        try {
            $dbVersione = (string) DB::selectOne('SELECT VERSION() AS v')?->v;
        } catch (Throwable) {
            // database non raggiungibile: mostrato come "non disponibile"
        }

        $gestite = collect($this->sezioni())->flatMap(fn (array $s) => array_keys($s['campi']))->all();
        $altre = array_diff_key($this->env->read(), array_flip(array_merge($gestite, ['APP_KEY', 'DB_CONNECTION'])));

        return [
            'server' => [
                'PHP' => PHP_VERSION.' ('.PHP_SAPI.')',
                'Laravel' => app()->version(),
                'Database' => $dbVersione !== '' ? $dbVersione : 'non disponibile',
                'Ambiente' => app()->environment(),
                'Cache config' => app()->configurationIsCached() ? 'attiva' : 'non attiva',
                'Code (queue)' => config('queue.default'),
                'Sessioni' => config('session.driver'),
                'Cache' => config('cache.default'),
                'Fuso orario' => config('app.timezone'),
                // Se l'IP è quello del proxy, TRUSTED_PROXIES manca o è sbagliato
                'IP di questa richiesta' => (string) request()->ip(),
                'Richiesta in HTTPS' => request()->isSecure() ? 'sì' : 'no',
                'Proxy attendibili' => implode(', ', (array) config('trustedproxy.proxies')) ?: 'nessuno',
            ],
            'estensioni' => collect(['pdo_mysql', 'openssl', 'mbstring', 'intl', 'gd', 'exif', 'zip', 'curl', 'bcmath'])
                ->mapWithKeys(fn (string $e) => [$e => extension_loaded($e)])->all(),
            'env' => [
                'percorso' => $this->env->path(),
                'scrivibile' => $this->env->isWritable(),
                'backup' => $this->env->backupCount(),
                'app_key' => filled(config('app.key')),
            ],
            'altre' => array_keys($altre),
        ];
    }

    /** Regola: elenco di email separate da virgola. */
    private function elencoEmail(): \Closure
    {
        return function (string $attributo, mixed $valore, \Closure $fail): void {
            foreach (array_filter(array_map('trim', explode(',', (string) $valore))) as $email) {
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $fail("\"{$email}\" non è un indirizzo email valido.");
                }
            }
        };
    }

    /** Regola: indirizzo https a cui il server può collegarsi. */
    private function providerRaggiungibile(): \Closure
    {
        return function (string $attributo, mixed $valore, \Closure $fail): void {
            if (! ClienteOidc::raggiungibile((string) $valore)) {
                $fail('L\'indirizzo non è raggiungibile oppure è in una rete interna. Nel secondo caso chi gestisce il server aggiunge l\'host a OIDC_LOGIN_HOST_PRIVATI nel file .env.');
            }
        };
    }

    private function soloSuperAdmin(Request $request): void
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente && $utente->isSuperAdmin(), 403);
    }
}
