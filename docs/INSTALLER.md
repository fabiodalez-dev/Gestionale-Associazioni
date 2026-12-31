# Installer web: schema SQL iniettato nel database (design)

Data: 2026-10-22. Branch: `feature/installer-schema-sql` (da `feature/piattaforma-4`).

## Intento

L'installer web (`/install`) deve funzionare come quello di Pinakes: un dump del database **vuoto** (`database/installer/schema.sql`) viene iniettato nel database che l'utente configura nel wizard, invece di eseguire le migration Laravel a runtime. Motivi: nessuna dipendenza da `exec()` o dal client `mysql` sugli hosting condivisi, tempi brevi e risultato identico su ogni installazione, schema verificabile prima del rilascio.

## Obiettivi

- Il wizard scrive il `.env`, inietta lo schema nel database indicato, verifica che ogni tabella dichiarata esista, allinea ruoli e permessi e passa alla creazione del super admin.
- Il dump registra le migration già applicate: `php artisan migrate` (anche nell'aggiornamento in-app) esegue solo quelle nuove.
- Il dump è generato da un comando (`installer:genera-schema`), è deterministico e un test fallisce se è indietro rispetto a `database/migrations`.
- Reinstallare su un database che contiene già le tabelle dell'app le ricrea vuote solo con conferma esplicita; le tabelle estranee non vengono toccate.

## Non obiettivi

- Dati dimostrativi o email template nel dump (restano nel `DemoSeeder`, opzionale nel wizard).
- Supporto a database diversi da MySQL/MariaDB.
- Import via client `mysql` con fallback PDO come in Pinakes: qui il formato del dump è controllato, quindi basta PDO.

## Come funziona

1. `php artisan installer:genera-schema` crea `<nome>_schema_tmp` con le credenziali della connessione MySQL configurata, punta temporaneamente la connessione su quel database, esegue `migrate`, legge ogni tabella con `SHOW CREATE TABLE` (senza `AUTO_INCREMENT=`) e le righe di `migrations`, scrive il file e cancella il database temporaneo. La cache va in memoria durante la generazione perché il seeder dei permessi la svuota.
2. Formato del file: commenti `--`, ogni istruzione termina con `;` a fine riga, `SET FOREIGN_KEY_CHECKS = 0` all'inizio e `= 1` alla fine, `DROP TABLE IF EXISTS` + `CREATE TABLE` per ogni tabella in ordine alfabetico, un solo `INSERT INTO migrations`.
3. `App\Services\Installer\SchemaSql` (puro, senza database): divide il dump in istruzioni, estrae i nomi delle tabelle (rifiutando parsing parziali e duplicati) e delle migration registrate.
4. `InstallerService::installaSchema()` sostituisce `runMigrations()`: riconfigura la connessione `mysql` a runtime, esegue ogni istruzione con `unprepared`, riapre la connessione e confronta le tabelle presenti con quelle attese, poi lancia `RolesSeeder`. Ogni errore diventa un `RuntimeException` leggibile mostrato nel form del database.

## Sicurezza (dalla revisione)

Il wizard è raggiungibile senza login, e con `DROP TABLE` nel dump un database già in uso va protetto più di prima:

- `testDatabase()` riconosce un database **già installato** (tabella `utenti` con un super admin): in quel caso il wizard rifiuta di procedere anche con la conferma di sovrascrittura e rimanda a `php artisan app:disinstalla`, che fa prima il backup.
- Il wizard ha tre step (requisiti, database, super admin). Dopo l'import dello schema un marcatore `storage/app/installer-in-corso` contiene l'hash di un token presente solo nel cookie HttpOnly del browser che sta installando: lo step admin resta riservato a quel browser, e un altro visitatore viene mandato alla diagnosi.
- La diagnosi `/install/diagnosi` (sola lettura, solo finché manca il lock) mostra lo stato di lock, marcatore del wizard (assente, valido per questo browser, di un altro browser, scaduto), `.env` (presente, scrivibile, `APP_KEY` e `DB_*` valorizzate, senza mai mostrarne i valori), connessione al database, schema (assente, parziale, completo) e super admin, con un rimedio fisso per ogni anomalia. I percorsi sono relativi alla cartella dell'app. Gli errori degli step la linkano.
- Lo step admin chiude l'installazione **nella stessa richiesta** che crea il super admin: scrive il lock, cancella il marcatore, collega `public/storage`, autentica l'amministratore (con sessione rigenerata), dimentica il cookie `installer_token` e porta alla pagina di benvenuto `/benvenuto` (esito di `storage:link`, password dei backup mostrata una volta, istruzioni per il cron). I dati dimostrativi si caricano dopo il lock: se falliscono l'installazione resta chiusa.
- Il middleware `EnsureInstalled` chiude le rotte `/install` (e scrive il lock) appena rileva un super admin, senza eccezioni per il browser che installava. Così un lock perso in un deploy, o un wizard interrotto dopo la creazione dell'admin, non riapre l'installer su un'app in produzione.
- Le email di piattaforma non si configurano più nel wizard: finché `MAIL_MAILER` è `log` o `array` la pagina di benvenuto e la dashboard del super admin mostrano un avviso con il link a Impostazioni di sistema → Email.
- Il `.env` viene scritto **dopo** l'import riuscito: se l'import fallisce la configurazione precedente resta com'era.
- Il messaggio di conferma elenca le tabelle dell'app che verrebbero cancellate e ricreate vuote; le tabelle estranee non vengono toccate.
- Il wizard rifiuta server troppo vecchi (MySQL < 5.7.8, MariaDB < 10.2.7).

## Allineamento dello schema dopo un aggiornamento

`schema.sql` serve anche dopo l'installazione: `php artisan app:allinea-schema` (lanciato dall'aggiornamento in-app subito dopo `migrate`) confronta `information_schema` con le definizioni del dump (`SchemaSql::definizioni()`) e aggiunge le tabelle e le colonne mancanti, con la definizione del dump e nella stessa posizione. Solo aggiunte: mai `DROP`, mai modifiche di tipo. Gira sotto `GET_LOCK('<db>_allinea_schema', 0)`, quindi due processi non allineano insieme.

L'esito va in `storage/app/schema-allineato.json` (`versione`, `data`, `esito`). Il middleware `AllineaSchemaDopoAggiornamento` (gruppo web, dopo `EnsureInstalled`) lo confronta con `VERSION`: al primo caricamento dopo un cambio di versione, ad app installata e fuori dalla manutenzione, prende il lock, ricontrolla il marcatore e ripara; un errore va nel log e non blocca la richiesta. `SchemaAllineatoCheck` mostra l'esito nella pagina di salute (errori → failed, marcatore assente o vecchio → warning).

## Verifica

- `tests/Feature/Installer/SchemaSqlTest.php`: parsing e allineamento dump/migration (gira su SQLite in memoria, sempre).
- `tests/Feature/Installer/InstallaSchemaMysqlTest.php`: iniezione reale su MySQL, `migrate` senza nulla da fare, creazione admin, reinstallazione con tabella estranea. Si attiva con `INSTALLER_TEST_MYSQL_DSN`.
- `tests/Feature/Installer/AllineamentoSchemaMysqlTest.php`: colonna e tabella cancellate a mano ricreate identiche, dati intatti, idempotenza, lock occupato, riparazione dal middleware. Si attiva con `INSTALLER_TEST_MYSQL_DSN`.
- Prova manuale del wizard nel browser su un database inesistente creato dal wizard (MySQL 9.6), più `InstallaSchemaMysqlTest` eseguito anche contro MariaDB 12.3.

## Da riga di comando

`php artisan app:installa` fa gli stessi passi senza il browser: tabelle nel database già configurato (solo se è vuoto), prima associazione, super admin e lock. Chiede i dati, oppure li prende dalle opzioni `--associazione`, `--email-associazione`, `--nome`, `--cognome`, `--email` e dalla variabile `INSTALLA_PASSWORD`. Serve nei [container](DOCKER.md), dove il wizard è spento (`INSTALLER_ENABLED=false`) e la configurazione arriva dalle variabili d'ambiente; un `.env` che non c'è non lo crea.

## Dietro un reverse proxy

Con Nginx, Caddy, Traefik, Docker o un tunnel davanti al gestionale, PHP riceve la richiesta dal proxy: senza altre indicazioni l'IP è quello del proxy e l'HTTPS non si vede.

1. Nel file `.env` scrivi `TRUSTED_PROXIES` con l'indirizzo o la rete del proxy, per esempio `127.0.0.1` oppure `172.18.0.0/16`, e controlla che `APP_URL` inizi con `https://` e che `SESSION_SECURE_COOKIE` sia `true`: l'installer li ricava dalla richiesta e senza il proxy attendibile li scrive per l'HTTP.
2. Se la configurazione è in cache, esegui `php artisan config:clear`.
   Se `SESSION_SECURE_COOKIE` manca, in produzione con `APP_URL` in `https://` vale `true`.
3. Il proxy deve conservare l'`Host` originale e riscrivere sempre `X-Forwarded-For` e `X-Forwarded-Proto`. In Nginx: `proxy_set_header Host $http_host;` (con `$host` si perde la porta, e i link firmati non valgono se il sito non sta sulla 443), `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`, `proxy_set_header X-Forwarded-Proto $scheme;`. `X-Forwarded-Host` non viene letto.
4. La porta interna deve essere raggiungibile solo dal proxy.

In «Impostazioni di sistema → Sistema» si vedono l'IP riconosciuto, se la richiesta risulta in HTTPS e i proxy attendibili.
