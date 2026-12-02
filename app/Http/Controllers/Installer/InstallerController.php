<?php

namespace App\Http\Controllers\Installer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Installer\AdminRequest;
use App\Http\Requests\Installer\DatabaseRequest;
use App\Rules\HostnameOIp;
use App\Services\Installer\InstallerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class InstallerController extends Controller
{
    /** Esito di storage:link passato alla pagina di benvenuto */
    public const SESSIONE_STORAGE = 'installer.storage_collegato';

    public function __construct(private readonly InstallerService $installer)
    {
        // Difesa in profondità rispetto a EnsureInstalled: con l'installer
        // disattivato il wizard non deve esistere, qualunque sia l'ordine
        // dei middleware
        abort_unless(config('installer.enabled'), 404);
    }

    /**
     * Gli step che scrivono (.env, schema, super admin) non girano MAI su
     * un'applicazione già installata, anche se il middleware venisse
     * aggirato: il lock è autorevole.
     */
    private function rifiutaSeInstallata(): void
    {
        abort_if(file_exists((string) config('installer.lock_file')), 404);
    }

    /**
     * Diagnosi dell'installazione (sola lettura): stato di lock, marcatore
     * del wizard, .env, connessione, schema e super admin, con il rimedio per
     * ogni anomalia. Solo finché l'app non è installata.
     */
    public function diagnosi(Request $request): View
    {
        $this->rifiutaSeInstallata();

        $token = $request->cookies->get((string) config('installer.in_progress_cookie'));

        return view('installer.diagnosi', [
            'step' => 0,
            'controlli' => $this->installer->diagnosi(is_string($token) ? $token : null),
            'altroBrowser' => $request->query('motivo') === 'altro-browser',
        ]);
    }

    /** Step 1 — requisiti di sistema */
    public function requirements(): View
    {
        return view('installer.requirements', [
            'req' => $this->installer->requirements(),
            'step' => 1,
        ]);
    }

    /** Step 2 — configurazione database */
    public function database(): View
    {
        return view('installer.database', [
            'step' => 2,
            'dbReady' => $this->installer->databaseReady(),
        ]);
    }

    /** Test di connessione AJAX dal form database */
    public function databaseTest(DatabaseRequest $request): JsonResponse
    {
        $esito = $this->installer->testDatabase(
            $request->validated(),
            $request->boolean('crea_database')
        );

        return response()->json($esito);
    }

    public function databaseStore(DatabaseRequest $request): RedirectResponse
    {
        $this->rifiutaSeInstallata();

        $cfg = $request->validated();

        $esito = $this->installer->testDatabase($cfg, $request->boolean('crea_database'));

        if (! $esito['ok']) {
            return back()
                ->withInput()
                ->withErrors(['database' => 'Connessione fallita: '.$esito['error']]);
        }

        // Un database con un'installazione completa non si tocca MAI dal
        // wizard (raggiungibile senza login): per reinstallare si passa
        // dalla CLI, che fa prima il backup
        if ($esito['installata']) {
            return back()
                ->withInput()
                ->withErrors(['database' => "Il database \"{$cfg['database']}\" contiene già un'installazione di Gestione Associazioni con un super amministratore. Per reinstallare da zero esegui prima \"php artisan app:disinstalla\" (fa il backup e svuota il database), oppure indica un altro database."]);
        }

        // Protezione database non vuoto (come l'installer di riferimento):
        // lo schema sovrascrive le tabelle con lo stesso nome, quindi si
        // procede solo con conferma esplicita, elencando cosa verrà perso
        if ($esito['tables'] > 0 && ! $request->boolean('consenti_non_vuoto')) {
            $daSovrascrivere = $this->installer->tabelleDaSovrascrivere($esito['tabelle']);
            $dettaglio = $daSovrascrivere === []
                ? 'Nessuna di queste è una tabella dell\'applicazione: resteranno intatte.'
                : sprintf('Le tabelle dell\'applicazione già presenti verranno cancellate e ricreate vuote (%d): %s. Le altre restano intatte.', count($daSovrascrivere), implode(', ', $daSovrascrivere));

            return back()
                ->withInput()
                ->withErrors(['database' => "Il database \"{$cfg['database']}\" contiene già {$esito['tables']} tabelle. {$dettaglio} Per procedere spunta \"Sovrascrivi le tabelle già presenti\"."]);
        }

        // Prima lo schema, poi il .env: se l'import fallisce la configurazione
        // precedente resta com'era e l'utente può correggere e riprovare
        try {
            $risultato = $this->installer->installaSchema($cfg);
        } catch (\Throwable $e) {
            report($e);

            return back()
                ->withInput()
                ->withErrors(['database' => 'Installazione dello schema fallita: '.$e->getMessage()]);
        }

        $valori = [
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $cfg['host'],
            'DB_PORT' => (string) $cfg['port'],
            'DB_DATABASE' => $cfg['database'],
            'DB_USERNAME' => $cfg['username'],
            'DB_PASSWORD' => (string) ($cfg['password'] ?? ''),
        ];

        // root() include l'eventuale sottocartella (es. /public o
        // /gestionale/public): gli URL generati devono partire da lì. Deriva
        // dall'header Host della richiesta, quindi si scrive nel .env solo se
        // è un URL http(s) con un host plausibile (stessa regola della pagina
        // Impostazioni di sistema); altrimenti resta l'APP_URL già presente
        $appUrl = rtrim($request->root(), '/');
        if ($this->appUrlValido($appUrl)) {
            $valori['APP_URL'] = $appUrl;
            if (parse_url($appUrl, PHP_URL_SCHEME) === 'https') {
                // Il sito è servito in https: il cookie di sessione non deve
                // mai viaggiare in chiaro
                $valori['SESSION_SECURE_COOKIE'] = 'true';
            }
        } else {
            Log::warning('Installer: APP_URL non scritto perché l\'URL della richiesta non è valido', ['url' => $appUrl]);
        }

        $this->installer->writeEnv($valori);

        // Token in cookie HttpOnly (non cifrato: il middleware EnsureInstalled
        // gira prima di EncryptCookies), valido quanto il marcatore
        $token = $this->installer->segnaWizardInCorso();
        $cookie = cookie(
            name: (string) config('installer.in_progress_cookie'),
            value: $token,
            minutes: (int) config('installer.in_progress_ttl_minutes', 120),
            path: '/',
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: 'lax',
        );

        return redirect()->route('installer.admin')
            ->withCookie($cookie)
            ->with('success', "Database configurato: schema installato ({$risultato['tabelle']} tabelle).");
    }

    /**
     * URL http(s) assoluto (max 255, come il campo APP_URL delle Impostazioni
     * di sistema) con un host che sia un nome host o un indirizzo IP.
     */
    private function appUrlValido(string $url): bool
    {
        if (Validator::make(['url' => $url], ['url' => ['required', 'string', 'max:255', 'url:http,https']])->fails()) {
            return false;
        }

        $host = (string) parse_url($url, PHP_URL_HOST);

        return HostnameOIp::valido(trim($host, '[]'));
    }

    /** Step 3 (ultimo) — super amministratore e prima associazione */
    public function admin(): View|RedirectResponse
    {
        if (! $this->installer->databaseReady()) {
            return redirect()->route('installer.database')
                ->withErrors(['database' => 'Configura prima il database.']);
        }

        if ($this->installer->adminExists()) {
            // Il middleware chiude già il wizard con un super admin presente:
            // qui resta solo la difesa in profondità
            $this->installer->markInstalled();

            return redirect('/login');
        }

        return view('installer.admin', ['step' => 3]);
    }

    /**
     * Crea il super admin e chiude l'installazione nella stessa richiesta:
     * lock scritto subito, marcatore in-corso eliminato, cookie del wizard
     * dimenticato e amministratore già autenticato. Tra la creazione
     * dell'admin e la fine del wizard non resta nessuna finestra in cui
     * /install* sia aperto (prima restavano gli step email e fine, per
     * due ore, al browser con il cookie). Le email di piattaforma si
     * configurano da Impostazioni di sistema: la dashboard lo ricorda
     * finché il mailer è log o array.
     */
    public function adminStore(AdminRequest $request): RedirectResponse
    {
        $this->rifiutaSeInstallata();

        if (! $this->installer->databaseReady()) {
            return redirect()->route('installer.database');
        }

        if ($this->installer->adminExists()) {
            $this->installer->markInstalled();

            return redirect('/login');
        }

        $admin = $this->installer->createAdmin($request->validated());

        // Prima di tutto il resto: anche se i dati demo fallissero,
        // l'installazione è chiusa e il wizard non si riapre
        $this->installer->markInstalled();
        $storageCollegato = $this->installer->collegaStorage();

        Auth::login($admin);
        $request->session()->regenerate();

        if ($request->boolean('dati_demo')) {
            try {
                $this->installer->seedDemo();
            } catch (\Throwable $e) {
                report($e);
                $request->session()->flash('warning', 'Installazione completata, ma i dati dimostrativi non sono stati caricati: il dettaglio è nel log dell\'applicazione.');
            }
        }

        $request->session()->flash(self::SESSIONE_STORAGE, $storageCollegato);

        return redirect()->route('benvenuto')
            ->withoutCookie((string) config('installer.in_progress_cookie'));
    }
}
