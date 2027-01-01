<?php

namespace App\Services\Installer;

use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Sistema\EnvEditor;
use App\Support\OraItaliana;
use Database\Seeders\DemoSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;

class InstallerService
{
    /** Segnale in sessione: password dei backup generata dal wizard, da mostrare a fine installazione. */
    public const SESSIONE_PASSWORD_BACKUP = 'installer.password_backup_generata';

    public function markInstalled(): void
    {
        $lockFile = config('installer.lock_file');

        file_put_contents($lockFile, 'Installata il '.OraItaliana::adesso()->format('Y-m-d H:i:s').PHP_EOL);
        @unlink((string) config('installer.in_progress_file'));

        // Hardening permessi: file sensibili leggibili solo dal proprietario
        @chmod($lockFile, 0600);

        $envFile = config('installer.env_file');
        if (file_exists($envFile)) {
            @chmod($envFile, 0600);
        }
    }

    /**
     * Primo avvio senza terminale (pacchetto caricato via FTP): crea il .env
     * da .env.example se manca e genera APP_KEY se è vuota, prima che
     * EncryptCookies la richieda. Non fa nulla se non può scrivere.
     * Ritorna true se il .env è stato creato adesso: la configurazione di
     * questa richiesta è già stata costruita senza, quindi il chiamante deve
     * rispondere con un redirect alla stessa pagina.
     */
    public function preparaEnv(): bool
    {
        $env = (string) config('installer.env_file');
        $creato = false;

        if (! file_exists($env)) {
            $esempio = base_path('.env.example');
            if (! is_file($esempio) || ! is_writable(dirname($env))) {
                return false;
            }
            if (! @copy($esempio, $env)) {
                return false;
            }
            @chmod($env, 0600);
            $creato = true;

            // .env.example è pensato per lo sviluppo: un sito creato dal
            // wizard è in produzione (niente stack trace pubblici, URL
            // generati da APP_URL e non dall'Host della richiesta)
            $this->writeEnv(['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'LOG_LEVEL' => 'warning']);
            config(['app.env' => 'production', 'app.debug' => false]);
        }

        if (blank(config('app.key')) && is_writable($env)) {
            $chiave = 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher', 'AES-256-CBC')));
            $this->writeEnv(['APP_KEY' => $chiave]);
            config(['app.key' => $chiave]);
        }

        return $creato;
    }

    /**
     * Il wizard è stato avviato da qualcuno: il marcatore esiste. Resta vero
     * anche oltre la scadenza (il TTL vale solo per il token del browser,
     * vedi wizardInCorso): con lo schema già importato e nessun super admin,
     * un marcatore scaduto non deve riaprire lo step admin a chiunque passi
     * di lì. La via d'uscita è quella indicata dalla diagnosi (/install/diagnosi):
     * eliminare il file in-corso (chi può farlo ha accesso al server) e
     * ricominciare dallo step database.
     */
    public function wizardRivendicato(): bool
    {
        return is_file((string) config('installer.in_progress_file'));
    }

    /**
     * Collegamento public/storage → storage/app/public (immagini caricate):
     * senza terminale lo fa l'installer allo step admin, subito dopo il lock. Ritorna false se il
     * link non si può creare (si rimedia dopo con php artisan storage:link).
     */
    public function collegaStorage(): bool
    {
        $link = public_path('storage');
        if (is_link($link) || file_exists($link)) {
            return true;
        }

        try {
            return Artisan::call('storage:link', ['--force' => true]) === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Segna che il wizard ha installato lo schema e sta proseguendo con lo
     * step admin: finché il marcatore esiste, quello step resta riservato al
     * browser con il token. Lo step admin scrive il lock e cancella il
     * marcatore nella stessa richiesta che crea il super admin.
     */
    public function segnaWizardInCorso(): string
    {
        $token = bin2hex(random_bytes(32));
        $file = (string) config('installer.in_progress_file');

        file_put_contents($file, hash('sha256', $token).PHP_EOL);
        @chmod($file, 0600);

        return $token;
    }

    /**
     * Il wizard è in corso E la richiesta arriva dal browser che lo sta
     * facendo (token del cookie corrispondente all'hash nel marcatore).
     */
    public function wizardInCorso(?string $token): bool
    {
        $file = (string) config('installer.in_progress_file');
        if ($token === null || $token === '' || ! is_file($file)) {
            return false;
        }

        $minuti = (int) config('installer.in_progress_ttl_minutes', 120);
        if ((filemtime($file) ?: 0) < time() - $minuti * 60) {
            return false;
        }

        $atteso = trim((string) file_get_contents($file));

        return $atteso !== '' && hash_equals($atteso, hash('sha256', $token));
    }

    /**
     * Diagnosi in sola lettura dello stato dell'installazione, per capire
     * perché il wizard è bloccato (wizard rivendicato da un altro browser,
     * marcatore scaduto, schema a metà, .env incompleto). Non mostra mai
     * valori del .env né percorsi assoluti: solo se le variabili sono
     * valorizzate e i percorsi relativi alla cartella dell'applicazione.
     * I rimedi sono testi fissi.
     *
     * @return list<array{chiave: string, titolo: string, stato: 'ok'|'attenzione'|'errore', descrizione: string, rimedio: ?string}>
     */
    public function diagnosi(?string $token): array
    {
        $lock = (string) config('installer.lock_file');
        $inCorso = (string) config('installer.in_progress_file');
        $ricomincia = sprintf('Elimina il file %s e ricomincia dallo step database.', self::percorsoVisibile($inCorso));

        $connessione = $this->diagnosiConnessione();
        $dbOk = $connessione['stato'] === 'ok';
        $schema = $dbOk ? $this->statoSchema() : null;
        $admin = $schema === 'completo' && $this->adminExists();

        $controlli = [];

        // Lock. Il caso "lock mancante con super admin presente" qui non
        // arriva: EnsureInstalled riscrive il lock e rimanda a /login prima
        // del controller
        if (is_file($lock)) {
            $controlli[] = self::controllo('lock', 'Lock di installazione', 'ok', sprintf('Presente (%s): l\'installazione è completata.', self::percorsoVisibile($lock)));
        } else {
            $controlli[] = self::controllo('lock', 'Lock di installazione', 'ok', 'Assente: l\'installazione non è ancora completata.');
        }

        // Marcatore del wizard in corso
        if (! is_file($inCorso)) {
            $controlli[] = self::controllo('marcatore', 'Wizard in corso', 'ok', 'Nessun wizard in corso.');
        } else {
            $minuti = (int) config('installer.in_progress_ttl_minutes', 120);
            $scaduto = (filemtime($inCorso) ?: 0) < time() - $minuti * 60;
            if ($scaduto) {
                $controlli[] = self::controllo('marcatore', 'Wizard in corso', 'attenzione', sprintf('Il wizard avviato più di %d minuti fa non è stato completato: il marcatore %s è scaduto e lo step admin resta bloccato.', $minuti, self::percorsoVisibile($inCorso)), $ricomincia);
            } elseif ($this->wizardInCorso($token)) {
                $controlli[] = self::controllo('marcatore', 'Wizard in corso', 'ok', 'Avviato da questo browser: puoi proseguire.');
            } else {
                $controlli[] = self::controllo('marcatore', 'Wizard in corso', 'attenzione', 'Il wizard è stato avviato da un altro browser: gli step successivi restano a quello.', 'Completa l\'installazione dal browser che l\'ha avviata. Se è stata interrotta: '.lcfirst($ricomincia));
            }
        }

        // .env
        $controlli[] = $this->diagnosiEnv();

        // Connessione al database
        $controlli[] = $connessione;

        // Schema
        $controlli[] = match ($schema) {
            null => self::controllo('schema', 'Schema del database', 'attenzione', 'Non verificabile senza una connessione al database.'),
            'assente' => self::controllo('schema', 'Schema del database', 'ok', 'Non ancora installato: lo installa lo step database.'),
            'parziale' => self::controllo('schema', 'Schema del database', 'errore', 'Installato a metà: la tabella utenti esiste ma il registro delle migration è vuoto (import interrotto).',
                'Ricomincia dallo step database spuntando "Sovrascrivi le tabelle già presenti": le tabelle dell\'applicazione vengono ricreate.'),
            default => self::controllo('schema', 'Schema del database', 'ok', 'Completo.'),
        };

        // Super admin
        $controlli[] = $admin
            ? self::controllo('admin', 'Super amministratore', 'ok', 'Presente.')
            : self::controllo('admin', 'Super amministratore', 'ok', 'Non ancora creato: lo crea l\'ultimo step del wizard.');

        return $controlli;
    }

    /**
     * Percorso da mostrare: relativo alla cartella dell'applicazione, oppure
     * solo il nome del file se sta altrove (mai un percorso assoluto).
     */
    public static function percorsoVisibile(string $percorso): string
    {
        $base = rtrim(base_path(), '/').'/';

        return str_starts_with($percorso, $base) ? substr($percorso, strlen($base)) : basename($percorso);
    }

    /**
     * @param  'ok'|'attenzione'|'errore'  $stato
     * @return array{chiave: string, titolo: string, stato: 'ok'|'attenzione'|'errore', descrizione: string, rimedio: ?string}
     */
    private static function controllo(string $chiave, string $titolo, string $stato, string $descrizione, ?string $rimedio = null): array
    {
        return compact('chiave', 'titolo', 'stato', 'descrizione', 'rimedio');
    }

    /** @return array{chiave: string, titolo: string, stato: 'ok'|'attenzione'|'errore', descrizione: string, rimedio: ?string} */
    private function diagnosiEnv(): array
    {
        $editor = app(EnvEditor::class);
        $nome = self::percorsoVisibile($editor->path());

        if (! is_file($editor->path())) {
            return self::controllo('env', 'File .env', 'errore', sprintf('%s non esiste.', $nome),
                'Rendi scrivibile la cartella dell\'applicazione e ricarica la pagina: il wizard lo crea da .env.example. In alternativa copia .env.example in .env a mano.');
        }

        $valori = $editor->read();
        $vuote = array_values(array_filter(
            ['APP_KEY', 'DB_CONNECTION', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME'],
            fn (string $k): bool => blank($valori[$k] ?? null),
        ));

        if (! $editor->isWritable()) {
            return self::controllo('env', 'File .env', 'errore', sprintf('%s non è scrivibile dal web server.', $nome),
                'Dai al file i permessi di scrittura per l\'utente del web server (dal pannello dell\'hosting o con chmod), poi ricarica la pagina.');
        }

        if ($vuote !== []) {
            return self::controllo('env', 'File .env', 'attenzione', sprintf('%s è scrivibile ma queste variabili sono vuote: %s.', $nome, implode(', ', $vuote)),
                in_array('APP_KEY', $vuote, true)
                    ? 'Ricarica la pagina: il wizard genera la APP_KEY. Le variabili DB_* le scrive lo step database.'
                    : 'Completa lo step database: è lui a scrivere le variabili DB_*.');
        }

        return self::controllo('env', 'File .env', 'ok', sprintf('%s presente e scrivibile, APP_KEY e DB_* valorizzate.', $nome));
    }

    /** @return array{chiave: string, titolo: string, stato: 'ok'|'attenzione'|'errore', descrizione: string, rimedio: ?string} */
    private function diagnosiConnessione(): array
    {
        $nome = (string) config('database.default');
        $cfg = (array) config("database.connections.{$nome}");
        // Connessione separata con un timeout breve: un host irraggiungibile
        // non deve tenere appesa la pagina
        $cfg['options'] = ((array) ($cfg['options'] ?? [])) + [PDO::ATTR_TIMEOUT => 5];
        config(['database.connections.installer_diagnosi' => $cfg]);

        try {
            DB::connection('installer_diagnosi')->getPdo();

            return self::controllo('database', 'Connessione al database', 'ok', 'Il database configurato nel .env risponde.');
        } catch (\Throwable $e) {
            report($e);
            $pdo = $e instanceof PDOException ? $e : ($e->getPrevious() instanceof PDOException ? $e->getPrevious() : null);
            $codice = (int) ($pdo?->errorInfo[1] ?? ($pdo !== null && is_numeric($pdo->getCode()) ? $pdo->getCode() : 0));

            // Solo una spiegazione per categoria: il messaggio del driver può
            // contenere host interni e nomi utente
            $descrizione = match ($codice) {
                2002, 2003, 2005, 2006 => 'Server del database non raggiungibile.',
                1045 => 'Accesso negato: nome utente o password del database non validi.',
                1044 => 'L\'utente del database non ha i permessi sul database indicato.',
                1049 => 'Il database indicato non esiste.',
                default => 'Connessione non riuscita (il dettaglio è nel log dell\'applicazione, storage/logs).',
            };

            return self::controllo('database', 'Connessione al database', 'errore', $descrizione,
                'Ricontrolla host, porta, nome del database, utente e password allo step database.');
        } finally {
            DB::purge('installer_diagnosi');
        }
    }

    /**
     * Stato dello schema sulla connessione di default (stessa logica di
     * databaseReady()): assente, parziale (utenti presente ma migrations
     * vuota o mancante) o completo.
     *
     * @return 'assente'|'parziale'|'completo'
     */
    private function statoSchema(): string
    {
        try {
            if (! Schema::hasTable('utenti')) {
                return 'assente';
            }

            return $this->databaseReady() ? 'completo' : 'parziale';
        } catch (\Throwable) {
            return 'assente';
        }
    }

    /**
     * Verifica dei requisiti di sistema.
     *
     * @return array{ok: bool, php: array{required: string, current: string, ok: bool}, extensions: array<string, bool>, writable: array<string, bool>, env_writable: bool}
     */
    public function requirements(): array
    {
        $req = config('installer.requirements');

        $phpOk = version_compare(PHP_VERSION, $req['php'], '>=');

        $extensions = [];
        foreach ($req['extensions'] as $ext) {
            $extensions[$ext] = extension_loaded($ext);
        }

        $writable = [];
        foreach ($req['writable'] as $path) {
            $writable[$path] = is_writable(base_path($path));
        }

        $envWritable = is_writable(config('installer.env_file'))
            || (! file_exists(config('installer.env_file')) && is_writable(base_path()));

        return [
            'ok' => $phpOk && ! in_array(false, $extensions, true)
                && ! in_array(false, $writable, true) && $envWritable,
            'php' => ['required' => $req['php'], 'current' => PHP_VERSION, 'ok' => $phpOk],
            'extensions' => $extensions,
            'writable' => $writable,
            'env_writable' => $envWritable,
        ];
    }

    /**
     * Tenta la connessione MySQL e, se richiesto, crea il database.
     * Restituisce anche quante tabelle contiene già il database di
     * destinazione (per avvisare prima di sovrascriverle) e se contiene
     * un'installazione completa (tabella utenti con un super admin): in
     * quel caso il wizard non deve mai cancellare nulla.
     *
     * @param  array{host: string, port: int|string, database: string, username: string, password: ?string}  $cfg
     * @return array{ok: bool, error: ?string, tables: int, tabelle: list<string>, installata: bool, server: ?string}
     */
    public function testDatabase(array $cfg, bool $creaDatabase = false): array
    {
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%s', $cfg['host'], $cfg['port']),
                $cfg['username'],
                (string) ($cfg['password'] ?? ''),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $nomeDb = str_replace('`', '', $cfg['database']);

            if ($creaDatabase) {
                $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$nomeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }

            $pdo->exec("USE `{$nomeDb}`");

            $stmt = $pdo->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME'
            );
            $stmt->execute([$nomeDb]);
            /** @var list<string> $nomiTabelle */
            $nomiTabelle = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $versione = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            if ($errore = $this->versioneServerTroppoVecchia($versione)) {
                return ['ok' => false, 'error' => $errore, 'tables' => 0, 'tabelle' => [], 'installata' => false, 'server' => $versione];
            }

            return [
                'ok' => true,
                'error' => null,
                'tables' => count($nomiTabelle),
                'tabelle' => $nomiTabelle,
                'installata' => $this->contieneInstallazione($pdo, $nomeDb),
                'server' => $versione,
            ];
        } catch (PDOException $e) {
            // Il messaggio del driver (SQLSTATE, testo del server, a volte il
            // nome dell'host interno) resta nel log: al browser va solo una
            // spiegazione per categoria, senza il testo grezzo dell'errore
            report($e);

            return ['ok' => false, 'error' => $this->messaggioConnessioneFallita($e, $cfg), 'tables' => 0, 'tabelle' => [], 'installata' => false, 'server' => null];
        }
    }

    /**
     * Spiegazione per l'utente di una connessione fallita, in base al codice
     * del driver MySQL, costruita solo con i parametri inseriti nel form.
     *
     * @param  array{host: string, port: int|string, database: string, username: string, password: ?string}  $cfg
     */
    private function messaggioConnessioneFallita(PDOException $e, array $cfg): string
    {
        $codice = (int) ($e->errorInfo[1] ?? (is_numeric($e->getCode()) ? $e->getCode() : 0));

        return match ($codice) {
            2002, 2003, 2005 => sprintf('server non raggiungibile su %s:%s. Verifica host e porta (il dettaglio è nel log dell\'applicazione).', $cfg['host'], $cfg['port']),
            1045 => sprintf('accesso negato per l\'utente "%s". Verifica nome utente e password.', $cfg['username']),
            1044 => sprintf('l\'utente "%s" non ha i permessi sul database "%s".', $cfg['username'], $cfg['database']),
            1049 => sprintf('il database "%s" non esiste. Spunta "Crea il database" se l\'utente ha i permessi, oppure crealo dal pannello dell\'hosting.', $cfg['database']),
            default => 'impossibile connettersi con questi parametri. Verifica host, porta, nome utente e password; il dettaglio dell\'errore è nel log dell\'applicazione (storage/logs).',
        };
    }

    /**
     * Messaggio d'errore se il server è più vecchio del minimo supportato
     * dallo schema (colonne json, utf8mb4_unicode_ci), altrimenti null.
     */
    public function versioneServerTroppoVecchia(string $versione): ?string
    {
        $mariadb = stripos($versione, 'mariadb') !== false;
        $minima = (string) config($mariadb ? 'installer.min_mariadb' : 'installer.min_mysql');
        preg_match('/\\d+(?:\\.\\d+){1,2}/', $versione, $m);
        $numero = $m[0] ?? '0';

        if (version_compare($numero, $minima, '>=')) {
            return null;
        }

        return sprintf('Server %s troppo vecchio (%s): serve almeno %s %s.', $mariadb ? 'MariaDB' : 'MySQL', $versione, $mariadb ? 'MariaDB' : 'MySQL', $minima);
    }

    /**
     * Tabelle dell'applicazione già presenti nel database di destinazione:
     * sono quelle che l'installazione cancellerebbe e ricreerebbe vuote.
     *
     * @param  list<string>  $esistenti
     * @return list<string>
     */
    public function tabelleDaSovrascrivere(array $esistenti): array
    {
        $file = (string) config('installer.schema_file');
        $attese = is_file($file) ? SchemaSql::tabelle((string) file_get_contents($file)) : [];

        return array_values(array_intersect($attese, array_map('strtolower', $esistenti)));
    }

    /**
     * Il database contiene già un'installazione dell'app (un super admin)?
     * Letto con la connessione dell'installer, non con quella del .env.
     */
    private function contieneInstallazione(PDO $pdo, string $nomeDb): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
        $stmt->execute([$nomeDb, 'utenti']);
        if ((int) $stmt->fetchColumn() === 0) {
            return false;
        }

        try {
            return (int) $pdo->query("SELECT COUNT(*) FROM `{$nomeDb}`.`utenti` WHERE `ruolo` = 'super_admin'")->fetchColumn() > 0;
        } catch (PDOException) {
            // Tabella `utenti` di un'altra applicazione, senza colonna ruolo
            return false;
        }
    }

    /**
     * Dati dimostrativi (solo contenuti, nessun account utente).
     */
    public function seedDemo(): void
    {
        Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
    }

    /**
     * Scrive (o aggiorna) coppie KEY=VALUE nel file .env tramite EnvEditor
     * (lo stesso della pagina Impostazioni di sistema): rifiuta a capo e
     * NUL, quota il valore in modo che phpdotenv lo rilegga identico
     * (verificato rileggendo il contenuto generato), sostituzione atomica.
     * Il valore inserito dall'utente non passa mai da preg_replace come
     * stringa di sostituzione: una password con "$1" o "\1" verrebbe
     * interpretata come backreference e scritta corrotta.
     *
     * @param  array<string, string>  $valori
     *
     * @throws \InvalidArgumentException se una chiave o un valore non è ammesso
     * @throws RuntimeException se il file non è scrivibile o il valore non sopravviverebbe alla rilettura
     */
    public function writeEnv(array $valori): void
    {
        $envFile = (string) config('installer.env_file');

        // Senza .env si parte da .env.example, come in preparaEnv()
        if (! file_exists($envFile) && is_file(base_path('.env.example'))) {
            if (@copy(base_path('.env.example'), $envFile)) {
                @chmod($envFile, 0600);
            }
        }

        app(EnvEditor::class)->write($valori);
    }

    /**
     * Applica a runtime la configurazione DB appena scritta nel .env.
     *
     * @param  array{host: string, port: int|string, database: string, username: string, password: ?string}  $cfg
     */
    public function configuraConnessione(array $cfg): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.url' => null,
            'database.connections.mysql.unix_socket' => '',
            'database.connections.mysql.host' => $cfg['host'],
            'database.connections.mysql.port' => $cfg['port'],
            'database.connections.mysql.database' => $cfg['database'],
            'database.connections.mysql.username' => $cfg['username'],
            'database.connections.mysql.password' => (string) ($cfg['password'] ?? ''),
        ]);

        DB::purge('mysql');
        DB::setDefaultConnection('mysql');
    }

    /**
     * Inietta lo schema del database vuoto (database/installer/schema.sql)
     * nel database configurato, come fa l'installer di Pinakes: niente
     * migration a runtime, un unico dump controllato eseguito istruzione per
     * istruzione via PDO (funziona anche dove exec() è disabilitato).
     * Il dump registra anche le migration già applicate, così gli
     * aggiornamenti futuri eseguono solo quelle nuove. Alla fine verifica che
     * ogni tabella dichiarata esista e allinea ruoli e permessi.
     *
     * @param  array{host: string, port: int|string, database: string, username: string, password: ?string}  $cfg
     * @return array{tabelle: int, migrazioni: int}
     *
     * @throws RuntimeException se il file manca, è incompleto o l'import non produce tutte le tabelle
     */
    public function installaSchema(array $cfg): array
    {
        $file = (string) config('installer.schema_file');
        if (! is_file($file) || ! is_readable($file)) {
            throw new RuntimeException('File dello schema non trovato: '.str_replace(base_path().'/', '', $file).'. Genera il file con "php artisan installer:genera-schema".');
        }

        // Centinaia di DDL: su hosting con max_execution_time a 30 secondi
        // l'import morirebbe a metà (e la chiusura del browser non deve
        // interromperlo)
        @set_time_limit(0);
        ignore_user_abort(true);

        $sql = (string) file_get_contents($file);
        $istruzioni = SchemaSql::istruzioni($sql);
        $attese = SchemaSql::tabelle($sql);
        $migrazioni = SchemaSql::migrazioni($sql);

        $this->configuraConnessione($cfg);
        $connessione = DB::connection('mysql');

        foreach ($istruzioni as $i => $istruzione) {
            try {
                $connessione->unprepared($istruzione);
            } catch (\Throwable $e) {
                // Il QueryException di Laravel include l'intera istruzione nel
                // messaggio: all'utente basta l'errore del server, accorciato
                $messaggio = $e->getPrevious()?->getMessage() ?? $e->getMessage();

                throw new RuntimeException(sprintf(
                    'Errore nell\'istruzione %d di %d dello schema (%s): %s',
                    $i + 1,
                    count($istruzioni),
                    Str::limit(preg_replace('/\s+/', ' ', $istruzione) ?? '', 80),
                    Str::limit($messaggio, 300),
                ), 0, $e);
            }
        }

        // Connessione nuova: l'elenco tabelle deve vedere quelle appena create
        DB::purge('mysql');
        $presenti = array_map('strtolower', Schema::connection('mysql')->getTableListing(schemaQualified: false));
        $mancanti = array_values(array_diff($attese, $presenti));
        if ($mancanti !== []) {
            throw new RuntimeException('Schema importato in modo incompleto. Tabelle mancanti: '.implode(', ', $mancanti));
        }

        Artisan::call('db:seed', ['--class' => RolesSeeder::class, '--force' => true]);

        return ['tabelle' => count($attese), 'migrazioni' => count($migrazioni)];
    }

    /**
     * Il database è raggiungibile e migrato?
     */
    public function databaseReady(): bool
    {
        try {
            // `utenti` esiste e il registro delle migration è popolato: l'INSERT
            // in `migrations` è l'ultima istruzione dello schema, quindi un
            // import interrotto a metà non passa per "pronto"
            return Schema::hasTable('utenti')
                && Schema::hasTable('migrations')
                && DB::table('migrations')->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @phpstan-impure legge il database: un'altra richiesta può averlo creato nel frattempo */
    public function adminExists(): bool
    {
        return $this->databaseReady()
            && Utente::query()->where('ruolo', 'super_admin')->exists();
    }

    /**
     * Crea l'associazione iniziale e il super admin.
     *
     * @param  array{associazione_nome: string, associazione_email: string, nome: string, cognome: string, email: string, password: string}  $dati
     */
    public function createAdmin(array $dati): Utente
    {
        $admin = DB::transaction(function () use ($dati) {
            $associazione = Associazione::create([
                'nome' => $dati['associazione_nome'],
                'email' => $dati['associazione_email'],
                'attiva' => true,
            ]);

            $admin = Utente::create([
                'nome' => $dati['nome'],
                'cognome' => $dati['cognome'],
                'email' => $dati['email'],
                'password_hash' => Hash::make($dati['password']),
                'ruolo' => 'super_admin',
                'associazione_id' => $associazione->id,
                'attivo' => true,
            ]);

            $admin->assignRole('super_admin');

            return $admin;
        });

        // Solo il wizard crea il primo super admin: è un'installazione nuova,
        // quindi i backup nascono cifrati. Le installazioni esistenti non
        // passano di qui e restano come sono
        if ($this->generaPasswordBackup() !== null && app()->bound('session')) {
            session()->put(self::SESSIONE_PASSWORD_BACKUP, true);
        }

        return $admin;
    }

    /**
     * Genera la password degli archivi di backup (BACKUP_ARCHIVE_PASSWORD) se
     * nel .env è vuota e il file è scrivibile. Gli zip includono il .env (serve
     * al ripristino), quindi senza password conterrebbero in chiaro le
     * credenziali del database e la APP_KEY. Una password già presente non
     * viene mai toccata: i backup esistenti restano apribili.
     *
     * @return string|null la password generata, null se non è stata generata
     */
    public function generaPasswordBackup(): ?string
    {
        $editor = app(EnvEditor::class);
        // Senza .env la configurazione arriva dalle variabili d'ambiente (container): non se ne crea uno
        if (! is_file($editor->path()) || filled($editor->get('BACKUP_ARCHIVE_PASSWORD')) || ! $editor->isWritable()) {
            return null;
        }

        $password = self::nuovaPasswordBackup();

        try {
            $this->writeEnv(['BACKUP_ARCHIVE_PASSWORD' => $password]);
        } catch (\InvalidArgumentException|RuntimeException $e) {
            report($e);

            return null;
        }
        config(['backup.backup.password' => $password]);

        return $password;
    }

    /**
     * Password del wizard da mostrare una sola volta nella pagina di benvenuto:
     * la sessione conserva solo il segnale "generata adesso", il valore si
     * rilegge dal .env. Dopo la lettura il segnale sparisce.
     */
    public function passwordBackupDaMostrare(): ?string
    {
        if (! app()->bound('session') || ! session()->pull(self::SESSIONE_PASSWORD_BACKUP, false)) {
            return null;
        }

        $password = app(EnvEditor::class)->get('BACKUP_ARCHIVE_PASSWORD');

        return $password !== '' ? $password : null;
    }

    /**
     * Password casuale per gli archivi: solo lettere e cifre (niente simboli
     * da quotare nel .env o da digitare male aprendo lo zip), 32 caratteri.
     */
    public static function nuovaPasswordBackup(): string
    {
        return Str::password(32, letters: true, numbers: true, symbols: false, spaces: false);
    }
}
