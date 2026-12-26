# Gestionale Associazioni

Piattaforma **multi-tenant** per la gestione completa della vita di un'associazione: soci e tesseramento, iscrizioni dal sito, quote e pagamenti, eventi con prenotazioni e biglietti, economia, registro e organi sociali, comunicazione, volontari, spazi, progetti e riunioni. Una sola installazione serve molte associazioni; ognuna ha il proprio mini-sito pubblico su `/a/{slug}` dove i cittadini si iscrivono, prenotano e pagano, e un'area riservata per i soci.

Costruita con **Laravel 13 / PHP 8.4+**. Si installa anche su un **hosting condiviso senza terminale**: si carica il pacchetto via FTP, si apre il sito e un wizard fa il resto. Gli aggiornamenti si applicano **dalla dashboard**, con backup e rollback, sul modello dell'updater di [Pinakes](https://github.com/fabiodalez-dev/Pinakes).

![Dashboard](docs/screenshots/dashboard.png)

---

## Indice

- [Caratteristiche principali](#caratteristiche-principali)
- [Screenshot](#screenshot)
- [Funzionalità in dettaglio](#funzionalità-in-dettaglio)
- [Requisiti](#requisiti)
- [Installazione](#installazione)
- [Aggiornamenti](#aggiornamenti)
- [Pubblicare una versione](#pubblicare-una-versione)
- [Architettura](#architettura)
- [Sviluppo e test](#sviluppo-e-test)
- [Sicurezza e privacy](#sicurezza-e-privacy)
- [Licenza](#licenza)

---

## Caratteristiche principali

- 🏢 **Multi-tenant** — isolamento dei dati per associazione a livello di framework; il super admin passa da un'associazione all'altra; le associazioni possono iscriversi da sole alla piattaforma (con conferma email e approvazione).
- 🌐 **Mini-sito pubblico per associazione** — catalogo eventi con ricerca e filtri, iscrizione soci con modulo configurabile, prenotazioni, donazioni, trasparenza, sostenitori, galleria, calendario ICS, sitemap, feed RSS e anteprime per i social.
- 📝 **Iscrizioni** — modulo pubblico costruito dall'associazione (campi standard e personalizzati, consensi, testi), richieste da approvare con tutti i dati della persona in vista, modalità diretta o con approvazione, preiscrizione via QR.
- 🎫 **Tesseramento** — tessere con QR e PDF (A4, CR80, A4 da 10), verifica pubblica, check-in con scanner, kiosk, lettori USB e file dei lettori offline, registro delle presenze in sede, rinnovi self-service, campagna rinnovi, apertura anno sociale, stampa massiva anche in coda.
- 💶 **Quote e pagamenti** — quote per tipo socio, link di pagamento, Stripe, PayPal e Satispay con credenziali per associazione, addebiti SEPA, estratto conto bancario da abbinare, ricevute numerate con verifica pubblica, estratto conto del socio, pagamenti doppi da verificare, solleciti, prima nota automatica.
- 🗓️ **Eventi** — capienza e lista d'attesa con promozione automatica, approvazione, eventi a pagamento, biglietti con QR, presenze, serie ricorrenti, feedback, galleria, budget e spese.
- 📋 **Registro e governance** — libro soci ufficiale (PDF/Excel), cessazioni, organi sociali e cariche, riunioni del direttivo con votazioni e verbale, assemblee dei soci con aventi diritto, appello, quorum, deleghe, voto online ed elezioni, verbali firmati, decisioni, adempimenti, scadenzario.
- 🏅 **Modalità ASD/SSD** — per associazioni e società sportive dilettantistiche, da accendere nelle configurazioni: certificati medici con promemoria e controllo al check-in, stagione sportiva, tesseramenti sportivi, corsi e centri estivi con lezioni, abbonamenti e carnet di ingressi, istruttori con ore e compensi, firma e certificato nei moduli pubblici, ricevute con chi ha pagato e dati fiscali configurabili, natura istituzionale o commerciale in prima nota.
- 🤝 **Organizzazione** — volontari con turni, candidature e registro ore con attestato; spazi con prenotazioni, conflitti e calendario delle chiusure; attrezzature con codici, etichette, prestiti e revisione inventariale; progetti con milestone e report; CRM a colonne, contatti esterni, sponsor, referral.
- ✉️ **Comunicazione** — email brandizzate con SMTP per associazione, coda e log, template, newsletter con opt-out, annunci e convocazioni, sondaggi, compleanni, notifiche.
- 👤 **Account e area soci** — registrazione con verifica email, area riservata (tessera, quote, prenotazioni, dati personali), richieste di modifica dati, **rubrica interna dei soci** con consenso e contatto mediato, export e cancellazione GDPR.
- 🔐 **Sicurezza** — 2FA, ruoli e permessi per modulo, perimetro per sede, audit di accessi e modifiche, blocco tentativi, CSP, honeypot, backup pianificati, API REST documentate con token.
- 📦 **Installazione e aggiornamento senza terminale** — pacchetto di release con tutto dentro, wizard web che inietta lo schema SQL nel database vuoto, aggiornamenti dalla dashboard con verifica del pacchetto, backup e rollback.

---

## Screenshot

### Installazione guidata
Requisiti del server e configurazione del database: lo schema viene iniettato nel database indicato, senza terminale.

![Installer: requisiti](docs/screenshots/installer-requisiti.png)
![Installer: database](docs/screenshots/installer-database.png)

### Soci e richieste di iscrizione
![Soci](docs/screenshots/soci.png)
![Richieste iscrizione](docs/screenshots/richieste-iscrizione.png)

### Tessere, quote e rinnovi
![Tessere](docs/screenshots/tessere.png)
![Quote e pagamenti](docs/screenshots/quote.png)
![Campagna rinnovi](docs/screenshots/campagna-rinnovi.png)

### Eventi e calendario
![Eventi](docs/screenshots/eventi.png)
![Calendario](docs/screenshots/calendario.png)

### Economia e statistiche
![Prima nota](docs/screenshots/prima-nota.png)
![Statistiche annuali](docs/screenshots/statistiche.png)

### Organizzazione
Riunioni, volontari e turni, contatti; spazi prenotabili dai soci, anche a pagamento, posizioni da volontario sul sito, sostituzioni e scambi di turno. Inoltre: controlli delle attrezzature, mezzi e fogli di viaggio, più documenti nel cestino insieme.

![Riunioni del direttivo](docs/screenshots/riunioni.png)
![Volontari e turni](docs/screenshots/volontari-turni.png)
![CRM a colonne](docs/screenshots/crm.png)

### Configurazione e modulo di iscrizione
![Configurazioni](docs/screenshots/configurazioni.png)
![Costruttore del modulo di iscrizione](docs/screenshots/modulo-iscrizione.png)

### Mini-sito pubblico
![Home pubblica](docs/screenshots/frontend-home.png)
![Eventi pubblici](docs/screenshots/frontend-eventi.png)
![Modulo di iscrizione pubblico](docs/screenshots/frontend-iscriviti.png)

### Aggiornamenti dalla dashboard
![Aggiornamenti](docs/screenshots/aggiornamenti.png)

---

## Funzionalità in dettaglio

### Soci
Anagrafica completa con stati (in attesa, attivo, sospeso, radiato…), tipi e categorie, sedi, tag, gruppi dinamici, filtri salvati, ricerca globale ⌘K, note interne, storico attività, documenti del socio, foto. **Campi personalizzati** di nove tipi (testo, email, telefono, numero, data, url, area di testo, scelta, casella) con validazione per tipo, obbligatorietà separata per segreteria e modulo pubblico, modificabili anche con dati già inseriti. Dati di nascita ricavati dal codice fiscale, città, provincia e CAP dal dataset dei comuni, ricerca globale anche per telefono, tessera e QR. Import CSV/Excel con mappatura delle colonne, anteprima, aggiornamento dei soci già presenti, avanzamento a blocchi e storico delle importazioni con il CSV degli errori da reimportare, export CSV/Excel, rilevazione e unione dei duplicati, azioni in blocco, nuclei familiari, soci minorenni con tutore, cestino con ripristino, registro delle modifiche per area, con esportazioni, invii, cambi di cariche, durata a scelta ed esportazione CSV, controllo di integrità dei dati con riparazione guidata.

### Iscrizioni dal sito
Ogni associazione costruisce il proprio modulo (`/a/{slug}/iscriviti`): campi standard da mostrare o nascondere, campi personalizzati, obbligatorietà, testi e consensi. La richiesta crea un socio preiscritto e arriva agli admin con tutti i dati della persona in vista; approvazione con delibera, tessera e quota in un clic (email di benvenuto con link di pagamento), oppure rifiuto motivato. Modalità diretta senza approvazione. Preiscrizione da QR di invito, anche senza account. Richieste di modifica dati dall'area soci con approvazione. Sito e moduli anche in **inglese, tedesco, francese e spagnolo**, a scelta dell'associazione. Inoltre: domande su carta nella stessa seduta di ammissione, con ricorso e scheda «Non ammesso».

### Tessere e rinnovi
Tessere con numero progressivo, QR e PDF da template configurabile in A4, CR80 o A4 da 10 biglietti, verifica pubblica (HTML e JSON), scanner, kiosk, lettori di codici USB, ricerca per nome e file dei lettori offline per il check-in, ruolo Addetto check-in, registro delle presenze in sede con kiosk all'ingresso, tessere automatiche all'approvazione. L'anno può essere quello solare o un anno sociale con giorno e mese di inizio scelti dall'associazione. Rinnovo dall'area soci con pagamento online, campagna rinnovi con email personalizzate e promemoria multi-step, apertura del nuovo anno sociale con generazione delle quote, stampa massiva (in coda oltre le 500 tessere, con il link allo ZIP), storico tesseramento esportabile.

### Quote e pagamenti
Quote per anno e tipo socio, pagamento registrato in sede o online (Stripe, PayPal, Satispay, credenziali per associazione), link pubblico di pagamento, ricevute PDF numerate con codice di verifica pubblica (anche per le prenotazioni degli eventi), solleciti ai morosi con tracciamento, webhook idempotenti, pagamenti doppi messi da parte per la verifica. **Estratto conto del socio** con saldo, storni ed export, anche nell'area soci. Ogni incasso finisce in prima nota. Inoltre: bonifico con codice e QR, riduzioni e codici sconto, decadenza per morosità, un pagamento solo per più quote.

### Eventi
Eventi pubblici o riservati ai soci, bozze, catalogo pubblico con ricerca e filtri, immagine per i social generata per ogni evento, capienza con **lista d'attesa e promozione automatica**, prenotazioni con o senza approvazione, eventi a pagamento con conferma offline o online, biglietti PDF con QR e check-in la sera dell'evento (doppio passaggio rifiutato), partecipanti e foglio presenze, serie ricorrenti modificabili in blocco, feedback post-evento solo a chi ha partecipato, galleria pubblica o privata, budget e spese, sincronizzazione con Google Calendar, export ICS. Inoltre: tariffe ed extra per evento, acconto e saldo, annullo e rinvio con avvisi, rimborsi anche online.

### Economia
Prima nota con categorie e movimenti automatici da quote, prenotazioni e donazioni, report economico per anno con export, **rendiconto per cassa** degli enti del Terzo settore (Modelli D ed E) in PDF con controllo di quadratura, rendiconto del **cinque per mille** con scadenze, **fatture elettroniche** in XML da caricare a mano e fatture dei fornitori importate dal file, donazioni dal sito pubblico anche ricorrenti, riepilogo annuale per il donatore e file per il 730 precompilato, raccolte fondi con rendiconto, rimborsi spese dei volontari, preventivo a confronto con il consuntivo, scadenzario unificato, solleciti.

### Modalità ASD/SSD
Spenta di default; accesa, aggiunge il menu **Sport**. Certificati medici con tipo e scadenza, promemoria al socio e al tutore, controllo al check-in (avviso o rifiuto) e verifica di quelli caricati dai moduli pubblici. Tesseramento a stagione sportiva (es. 2026/27) usato in tessere, quote, rinnovi e KPI. Qualifica del socio (socio, solo tesserato, entrambi), affiliazioni e tesseramenti sportivi. Corsi e centri estivi con lezioni come eventi riservati, capienza e lista d'attesa, piani a periodo e carnet scalati al check-in delle lezioni, quote per categoria separate dalla quota associativa. Istruttori con corsi, ore proposte dalle lezioni svolte, compensi a ore, a lezione o in percentuale, uscita in prima nota e riepilogo annuale con soglie scelte dall'associazione. Firma elettronica semplice e certificato nei moduli di iscrizione. Ricevute con chi ha pagato (il tutore per i minorenni), nota per la detrazione, piede e scorporo dell'IVA scritti dall'associazione con il consulente, natura istituzionale o commerciale di corsi, categorie e movimenti con il report diviso per natura. In dashboard certificati da sistemare, lezioni di oggi e carnet in esaurimento.

### Registro e governance
Libro soci ufficiale in PDF ed Excel, cessazioni formali con delibera, organi sociali e cariche con mandati in scadenza, riunioni del direttivo (convocazione, presenze, votazioni, bozza del verbale), **assemblee dei soci** (elenco degli aventi diritto con quota pagata, appello con lettura della tessera, quorum in prima e seconda convocazione, maggioranze per punto con esito calcolato, deleghe dall'area soci o dalla segreteria con limite per delegato, voto online dallo smartphone palese o segreto anche per i deleganti, partecipazione a distanza), **elezioni** degli organi (avviso email ai soci all'apertura delle candidature, candidature dall'area soci anche per liste, scheda segreta con preferenze, scrutinio con schede cartacee e regola di parità o ballottaggio tra i candidati a pari preferenze, proclamazione che aggiorna le cariche e comunica il risultato ai soci), **conflitti di interesse** (dichiarazione annuale dei titolari di cariche con raccolta e promemoria, stato della dichiarazione nell'elenco delle cariche e richiesta automatica ai nuovi titolari, conflitti per punto che escludono dal voto, registro PDF), verbali numerati con firmatari e approvazione, archivio delle decisioni, adempimenti ricorrenti con promemoria, documenti con cestino e link temporanei, sezione pubblica **Trasparenza**. Inoltre: modelli di delibera, ammissione dei soci in una seduta del direttivo, verbali firmati con un codice, libro dei verbali, consultazione dei libri sociali, dimissioni online.

### Organizzazione
Volontari con mansioni, disponibilità, turni a posti limitati, candidature dall'area soci, conferme, presenze, registro ore e attestato PDF. Spazi con prenotazioni, rilevazione dei conflitti e **calendario delle chiusure** per sede con le festività italiane, che vale anche per scadenze, promemoria e prestiti. Attrezzature con codice inventario, categorie, etichette con codice a barre e QR, prestiti con proroga e **revisione inventariale** con fotocamera, lettore USB o file. Progetti con milestone, avanzamento e report PDF. CRM a colonne (kanban), contatti esterni, sponsor con sezione pubblica, referral porta-un-amico, statistiche annuali con confronto e PDF, **bilancio sociale** annuale con le sezioni delle linee guida, dati calcolati dal gestionale, testi per sezione, approvazione con il verbale e pubblicazione in Trasparenza.

### Servizi ai soci
Tessera in Apple Wallet e Google Wallet, notifiche sul telefono insieme alle email automatiche, convenzioni in area soci e sul sito, taglie e consegna di divise e materiale, documenti da firmare con un codice ricevuto via email o SMS. Inoltre: iscrizione ai corsi online, area dell'istruttore con l'appello, scheda dei minori con ritiro, squadre e convocazioni, documenti per i soci e attestati di partecipazione con codice di verifica.

### Adempimenti
Registro dei volontari con polizze ed elenco per l'assicurazione, protocollo della corrispondenza, pratiche per RUNTS e Registro delle attività sportive con termini e dati pronti, safeguarding per ASD e SSD con segnalazioni riservate, registri dei trattamenti e delle violazioni dei dati (GDPR), bandi con preventivo e rendiconto. I termini sono nello scadenzario. L'invio ai portali pubblici si fa a mano. Inoltre: formazione e abilitazioni, infortuni con la denuncia, lotterie e tombole, tempi di conservazione e richieste sui dati, beneficiari e servizi erogati, con numeri senza persone, valore delle ore di volontariato e controlli fiscali del Terzo settore.

### Comunicazione
SMTP per associazione, layout email brandizzato, template modificabili, centro anteprime, coda con retry e log, notifiche di piattaforma. Annunci in bacheca, convocazioni di assemblea con email ai soci, **proposte dei soci** con raccolta di adesioni, soglia configurabile e inserimento nell'ordine del giorno, newsletter con anteprima e opt-out (doppio), sondaggi votabili dall'area soci e dagli account, **discussioni tra soci** per spazi tematici (anche per tag) con regolamento, segnalazioni, moderazione e riepilogo email, auguri di compleanno, contatti rapidi. Inoltre: moduli online con risposte e firma, indirizzi email da correggere, invii programmati, tessere per email, controllo del dominio di posta, **dettatura vocale** dei testi lunghi (facoltativa, con l'audio che resta sul dispositivo).

### Piattaforma e amministrazione
Registrazione autonoma delle associazioni (conferma email, revisione del super admin), sedi e **perimetro per sede** (operatori che vedono solo la propria sede), amministratori su invito, ruoli dell'associazione (presidente, tesoriere, segretario…, fino all'addetto al check-in che usa solo scanner, kiosk, presenze e appello) con matrice dei permessi, configurazioni (dati, logo, tesseramento, campi obbligatori, pagamenti, email, moduli pubblici), impostazioni di sistema, audit accessi, job falliti, cestino unificato, health check, **manuale operativo** interno (procedure per sezione, checklist da spuntare, collegamento agli adempimenti, guide per i soci, storico delle revisioni), calendario personale .ics per staff e soci, backup pianificati, API REST v1 (Sanctum e chiavi API) con documentazione OpenAPI ed endpoint `/api/v1/health`, **webhook in uscita** firmati, sitemap, `robots.txt`, dati strutturati e `llms.txt` per i motori di ricerca, pagine provate alla larghezza di un telefono, app installabile (PWA). Inoltre: esportazione completa di un'associazione e importazione in un'altra installazione, pagina dei backup con copia fuori dal server, doppio fattore per lo staff e dispositivi connessi, testo grande e contrasto alto, plugin installabili, conservati dagli aggiornamenti, tag per raggruppare le associazioni, e plugin attivi solo in quelle scelte.

---

## Requisiti

- PHP **8.4 o successivo** con `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `curl`, `fileinfo`, `gd`, `exif`, `zip`, `intl`. Con Composer serve anche `ftp` (è nella maggior parte delle installazioni); se non puoi averla aggiungi `--ignore-platform-req=ext-ftp`: manca solo la copia dei backup via FTP
- **MySQL 5.7.8+** o **MariaDB 10.2.7+** (colonne `json`, collation `utf8mb4_unicode_ci`); consigliato MySQL 8
- Consigliato: un cron ogni minuto (vedi sotto). Non è obbligatorio: senza, le attività programmate partono dalle visite al sito
- Solo per lavorare sui sorgenti: Composer 2, Node.js 22 e npm

---

## Installazione

### Su hosting condiviso, senza terminale (consigliato)

1. Scarica `gestionale-associazioni-vX.Y.Z.zip` dall'ultima [release](https://github.com/fabiodalez-dev/Gestionale-Associazioni/releases): contiene già tutto (`vendor/`, asset compilati), non serve né Composer né npm.
2. Estrai lo zip: trovi una cartella `gestionale-associazioni/`. Carica via FTP o File Manager **il contenuto** di quella cartella in `public_html` (l'app risponde su `https://tuodominio.it`), oppure l'intera cartella (risponde su `https://tuodominio.it/gestionale-associazioni`).
3. Nel pannello dell'hosting seleziona **PHP 8.4 o successivo** e crea un database MySQL con un utente.
4. Apri il sito nel browser: parte il wizard `/install`, che crea `.env` e chiave dell'applicazione, verifica i requisiti, inietta lo schema nel database e crea la prima associazione con il super admin. La creazione del super admin chiude l'installazione ed entra subito nel gestionale.
5. La pagina di benvenuto mostra il comando per il cron (cPanel → Cron Jobs, ogni minuto), già con il percorso dell'app: è consigliato perché manda le email in coda, i promemoria e i backup puntuali anche quando nessuno apre il sito. Il server di posta si configura da Impostazioni di sistema → Email: finché non lo fai la dashboard lo ricorda.

Il `.htaccess` nella radice fa passare tutte le richieste da `public/`; `app/`, `storage/`, `vendor/` e `.env` non sono raggiungibili dal browser e ogni cartella interna ha il proprio `.htaccess` di diniego, valido anche senza mod_rewrite (in quel caso l'app risponde su `/public/`). Se puoi scegliere la document root, puntala a `public/`.

Se la home risponde ma `/install`, `/login` e le altre pagine danno **errore 500** (succede su IONOS, dove la document root è un symlink), controlla che sul server ci siano i `.htaccess` di una versione 0.2.1 o successiva, **sia quello di radice sia `public/.htaccess`**: le versioni precedenti usavano riscritture relative che su quegli hosting falliscono. Molti client FTP nascondono i file che iniziano con il punto: abilita la visualizzazione dei file nascosti prima di caricare. Per verificare che PHP e l'app funzionino a prescindere dal `.htaccess`, apri `https://tuodominio.it/public/index.php/install`. L'app lo controlla anche da sola: la pagina di benvenuto alla fine dell'installazione e il controllo "Riscrittura degli URL" nella pagina di salute (`/health`) chiamano `/up` e `/public/index.php/up` e dicono quale `.htaccess` ricaricare; se il server non riesce a chiamare sé stesso il controllo risulta non verificabile, senza allarme.

Lo schema non viene creato eseguendo le migration a runtime ma importando `database/installer/schema.sql`, un dump del database vuoto (struttura più registro delle migration) eseguito istruzione per istruzione via PDO: funziona anche senza `exec()` né client `mysql`, in pochi secondi, sempre uguale. Le tabelle dell'applicazione già presenti vengono ricreate vuote solo dietro conferma esplicita; un database con un'installazione completa non viene mai toccato dal wizard; le tabelle estranee restano intatte. Dettagli in [docs/INSTALLER.md](docs/INSTALLER.md).

### Da sorgenti

```bash
git clone https://github.com/fabiodalez-dev/Gestionale-Associazioni.git
cd Gestionale-Associazioni
composer install --no-dev
npm install && npm run build
```

Apri `/install` nel browser (in sviluppo con `php artisan serve --no-reload`: il wizard scrive il `.env` e senza quell'opzione il server di sviluppo si riavvierebbe a metà richiesta).

In alternativa, installazione manuale da terminale (solo ruoli e permessi: il super amministratore si crea poi dal wizard `/install` oppure con `php artisan admin:recupera-accesso`):

```bash
composer install --no-dev
cp .env.example .env
php artisan key:generate
# configura APP_ENV=production, APP_DEBUG=false, APP_URL e DB_* nel .env
php artisan migrate --force
php artisan db:seed --class=RolesSeeder --force
npm install && npm run build
php artisan storage:link
```

Per un ambiente di sviluppo `php artisan migrate --seed` aggiunge anche utenti e dati dimostrativi con password `password` (`superadmin@example.com`, `admin@associazione-demo.test`): il seeder li crea solo con `APP_ENV=local` o `testing`.

### Avvio e attività in background

```bash
php artisan serve            # applicazione
php artisan queue:work --queue=default,stampa   # coda email, job e stampa massiva
# cron: * * * * * php artisan schedule:run
```

Su hosting condiviso, dove un worker permanente non si può tenere acceso, basta un cron ogni minuto:

```bash
cd /home/utente/public_html && php artisan schedule:run >> /dev/null 2>&1 && php artisan queue:work --queue=default,stampa --stop-when-empty --max-time=50 >> /dev/null 2>&1
```

Il percorso esatto lo mostrano la pagina finale dell'installer e, se il cron si ferma per più di un giorno, l'avviso in dashboard del super admin.

**Senza cron.** Se lo scheduler non dà segni di vita da più di 5 minuti, una visita al sito al minuto recupera dopo la risposta, entro 20 secondi, le attività che sarebbero dovute partire: prima le scadenze delle prenotazioni (con l'avanzamento della lista d'attesa) e la coda email, poi le altre, ciascuna una volta sola anche se ne ha saltate diverse, infine la coda dei job (non la stampa massiva delle tessere, che ha una coda sua lasciata al cron: senza cron la stampa oltre le 500 tessere viene rifiutata). I comandi girano nello stesso processo PHP, quindi funziona anche dove `exec` e `proc_open` sono disabilitati. Serve però PHP-FPM o LiteSpeed, che chiudono la risposta prima del lavoro: con Apache mod_php o CGI il visitatore aspetterebbe fino alla fine, quindi lì il recupero dal web resta spento e serve il cron. Restano fuori il backup (`backup:run`, troppo lungo per una richiesta web) e i battiti di `/health`, che così continua a segnalare che il cron manca. Le attività partono solo quando qualcuno apre il sito, quindi in ritardo nelle ore senza visite: per questo il cron resta consigliato.

### Comandi utili

```bash
php artisan app:disinstalla          # backup, poi svuota database e file caricati e riapre l'installer
php artisan admin:recupera-accesso   # recupero dell'accesso di un amministratore
php artisan admin:recupera-accesso <email> --riattiva   # riattiva un super admin disattivato
php artisan installer:genera-schema  # rigenera database/installer/schema.sql dopo una migration
php artisan app:allinea-schema       # aggiunge tabelle e colonne mancanti rispetto allo schema della versione
php artisan app:comuni-aggiorna --sorgente=/percorso/Elenco-comuni-italiani.csv --geonames=/percorso/IT.txt  # rigenera il dataset dei comuni da ISTAT e GeoNames
```

---

## Aggiornamenti

Il **super admin** trova in `/aggiornamenti` la versione installata e l'ultima release GitHub, i requisiti per aggiornare (PHP, zip, cartelle scrivibili, spazio libero, prova di scrittura reale), il pulsante di aggiornamento, il caricamento di un pacchetto per i server che non raggiungono GitHub, i backup scaricabili e lo storico.

L'aggiornamento, sul modello dell'updater di Pinakes: lock esclusivo, backup del database (spatie/laravel-backup, altrimenti dump in PHP puro se manca `mysqldump`), download del pacchetto della release verificato con il **digest sha256 dell'API GitHub** (fail-closed), estrazione con controllo anti zip-slip, prova a secco dei permessi prima di toccare un byte, manutenzione, backup dei file, copia preservando `.env`, `storage/` e upload, pulizia dei file orfani, svuotamento di OPcache, `migrate`, allineamento dello schema, permessi, template email e pulizia cache in un processo separato, riavvio della coda. Se qualcosa fallisce dopo la copia i file tornano com'erano; se anche il ripristino fallisce il sito resta in manutenzione con il percorso del backup nel messaggio. Un pacchetto più vecchio di quello installato viene rifiutato.

Da terminale, come proprietario dei file (utile dove PHP del web server non può scrivere l'app):

```bash
php artisan app:aggiorna
```

```bash
php artisan app:aggiorna --pacchetto=/percorso/gestionale-associazioni-vX.Y.Z.zip
```

Dettagli in [docs/AGGIORNAMENTI.md](docs/AGGIORNAMENTI.md); le novità di ogni versione sono nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.18.0

È una versione funzionale, con 2 migration che aggiungono solo tabelle; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **un plugin già acceso vale in tutte le associazioni, come prima**: per limitarlo, apri «Plugin» e scegli «Solo alcune»;
- **un plugin che si dichiara solo per la 0.17** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.18;
- **dove un plugin non vale** spariscono voci, pulsanti e permessi e le sue pagine non si aprono, anche per il super admin; i dati restano. La scelta decide chi lo usa, non che cosa può leggere il suo codice;
- **chi ha una sola associazione** non vede niente di nuovo.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.17.0

È una versione funzionale, con una migration che aggiunge solo colonne; una variabile di configurazione nuova, facoltativa (`PLUGIN_ATTIVI`). Prima di aggiornare, tieni presente che:

- **nessun plugin è incluso né acceso**: chi non ne installa non vede differenze. Un plugin è codice e legge i dati di tutte le associazioni: accendi solo quelli di chi conosci e fai prima un backup;
- **dopo ogni aggiornamento i plugin si riprovano**: chi non è compatibile con la versione nuova resta spento, con il motivo nella pagina «Plugin»;
- **anno della quota nelle ammissioni**: se la delibera cade in un anno sociale diverso da quello in corso, la pagina avvisa e chiede per quale anno creare quota e tessera. In partenza è l'anno in corso, come prima;
- **un nuovo comando nello scheduler**, `plugin:verifica`: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.16.0

È una versione funzionale, con 2 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **l'anno sociale non cambia da solo**: chi non lo sceglie in Configurazioni → Tesseramento non vede differenze. Se cambi la data ad anno iniziato, la pagina ti chiede per che anno valgono le tessere già emesse: finché non scegli, quei soci non si possono rinnovare. Se scegli l'anno prima, si spostano anche gli anni precedenti di chi è socio da più tempo, e con loro le statistiche e i totali per anno. Fai prima un backup;
- **le domande su carta** entrano nella seduta di ammissione dopo che ne scrivi la data in «Richieste iscrizione». Chi non ha un'email va avvisato a mano dell'esito;
- **chi è respinto si può conservare come «Non ammesso»**: controlla il tempo in Registri privacy → Conservazione (12 mesi in partenza). Nessuna scheda si cancella da sola;
- **il registro modifiche mostra molto di più**, a ognuno solo le aree e le sedi che già vede. Cambi di cariche, esportazioni e invii si registrano da questa versione in poi. Le attività si conservano 365 giorni, come prima: la durata si cambia in fondo alla pagina;
- **la dettatura vocale è spenta**. Funziona solo su computer, con Chrome dalla 139 o Firefox dalla 160, e scarica il riconoscimento della lingua sul dispositivo. È stata provata con un riconoscimento simulato, non con un microfono vero: provala prima di proporla agli altri;
- **nessun comando nuovo nello scheduler**: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.15.0

È una versione funzionale, con 7 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **controlla la pagina Backup** dopo l'aggiornamento: dove manca `mysqldump` il backup della notte falliva, ora lo fa il gestionale. Prova un ripristino almeno una volta;
- **la copia fuori dal server** parte solo con la password degli archivi: conservala altrove, senza non si aprono. Meglio SFTP o S3: con FTP cifrato PHP non controlla il certificato del server. Il collegamento a server veri non è stato provato: dopo averla accesa controlla che la prima copia sia arrivata;
- **il doppio fattore per lo staff è spento**. Se lo chiedi, ognuno ha 14 giorni per attivarlo e poi non entra finché non lo fa;
- **grigi, link e pulsanti sono un po' più scuri** per tutti, per leggersi meglio; il colore scelto dall'associazione non cambia;
- **per scaricare un backup** servono ora password e codice di verifica, e dalla pagina Aggiornamenti non si scarica più;
- **un bene «fuori uso» non si presta più**: ricontrolla lo stato dell'inventario;
- **le azioni esterne** mandano dati a servizi che scegli tu: aggiungili al registro dei trattamenti;
- **nuovi comandi nello scheduler** (`backup:richiesto`, `backup:copia-fuori` e i promemoria dei controlli): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.14.0

È una versione funzionale, con 7 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **quasi tutto è spento**: sostituzioni dei turni, consultazione dei libri e dimissioni online si accendono dalle loro pagine; le posizioni da volontario vanno sul sito una per una;
- **le regole vengono dal tuo statuto**: scrivi tu il testo e i termini delle dimissioni e della consultazione dei libri, e fai rileggere informativa e regolamenti a chi segue la privacy;
- **la firma con codice** è una firma elettronica semplice: per i verbali da depositare chiedi al notaio o al consulente se basta;
- **prima di mostrare un verbale ai soci** rileggilo: vedranno anche i nomi scritti nel testo. Gli allegati restano riservati;
- **la presa visione non è un consenso**: serve a dimostrare che un testo è stato letto e non blocca niente;
- **un nuovo comando nello scheduler**, `prese-visione:promemoria`: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.13.0

È una versione funzionale, con 8 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **i rimborsi online sono spenti** e provati solo con risposte simulate di Stripe, PayPal e Satispay: prima di usarli fai una prova con pochi euro. Quando sono accesi li può mandare chi ha il permesso di scrivere in economia; si rimborsa solo l'importo intero;
- **l'annullo di un evento è definitivo**: le prenotazioni si annullano e chi frequenta viene avvisato, ma i volontari dei turni vanno avvisati a mano;
- **«Revisore o consulente»** è una carica nuova di sola lettura. I ruoli personalizzati vanno ricontrollati; per un accesso a tempo c'è la data di fine in Ruoli e permessi;
- **un pagamento per più quote** vale per le quote con un link di pagamento ancora valido;
- **i movimenti ricorrenti** aspettano una conferma, salvo quelli che scegli di registrare da soli; la previsione di cassa è una stima;
- **i modelli di esportazione** non garantiscono il tracciato di un ente: confronta il file con le sue istruzioni;
- **tre nuovi comandi nello scheduler** (`accessi:avvisa-scadenza`, `movimenti:ricorrenti`, `rimborsi:controlla`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.12.0

È una versione funzionale, con 10 migration che aggiungono solo tabelle e colonne; tre variabili di configurazione nuove, tutte facoltative. Prima di aggiornare, tieni presente che:

- **correzione importante per chi incassa online**: nelle versioni precedenti il gestionale rifiutava le notifiche di Stripe e PayPal. Dopo l'aggiornamento apri il pannello di Stripe, cerca le notifiche (webhook) non riuscite e rimandale: le quote, le prenotazioni e le donazioni già pagate si registrano. Con PayPal l'incasso non partiva: controlla gli ordini rimasti approvati e non incassati;
- **ora di annunci ed eventi**: il gestionale leggeva come UTC le ore scritte a mano. Ora annunci e iscrizioni si aprono e si chiudono all'ora italiana scritta, e i calendari mostrano l'ora giusta. Se usi Google Calendar, premi «Sincronizza gli eventi futuri» in Configurazioni → Google Calendar: quelli già inviati restano altrimenti con l'ora sbagliata;
- **i controlli fiscali sono segnali, non un verdetto**: scegli regime fiscale e natura delle categorie di entrata e porta i numeri al consulente. Cambiare la natura di una categoria vale anche per i movimenti già scritti;
- **quasi tutto è spento**: accesso con Google, riepilogo settimanale, accettazione dello Statuto e tessera disegnata si accendono dalle loro pagine. Nessuna email in più parte da sola;
- **nell'iscrizione online senza account** la prima email contiene i link ai documenti; gli allegati PDF arrivano dopo la conferma dell'indirizzo;
- **l'accesso con Google** ha bisogno di credenziali create nella console di Google. Si scrivono in Impostazioni di sistema, che compila da sola le tre variabili facoltative `GOOGLE_LOGIN_*`. Chi lascia l'incarico va disattivato anche nel gestionale;
- **prima di stampare molte tessere disegnate** provane una e controlla QR, fronte e retro;
- **tre nuovi comandi nello scheduler** (`comunicazioni:invia-programmate`, `email:controlla-domini`, `riepilogo:settimanale`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.11.1

Contiene soprattutto correzioni, senza migration né nuove variabili di configurazione.

- **Assemblee con quota richiesta**: chi aveva pagato in contanti, con bonifico o con addebito SEPA restava fuori dall'elenco degli aventi diritto. Dopo l'aggiornamento, apri le assemblee non ancora tenute e aggiorna l'elenco.
- **Ruoli personalizzati**: chi vede i soci ma non ha il permesso di vedere le quote non trova più importi e pagamenti nella scheda del socio. Se gli servono, dagli il permesso sulle quote.
- **API**: `stato` segue la data di pagamento. I valori restano `Pagata` e `Da Pagare`, ma quote già pagate a mano che risultavano da pagare ora risultano pagate.

### Aggiornare alla 0.11.0

È una versione funzionale, con 2 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **l'esportazione completa contiene tutti i dati**: la chiedono solo l'amministratore e il presidente, con password e codice di verifica, e il file si scarica per 24 ore. Conservalo in un posto sicuro;
- **esportazione e importazione passano dalla coda `stampa`**: servono il cron vero e, con un worker, `--queue=default,stampa`;
- **l'importazione è del super admin** e vuole la stessa versione nelle due installazioni. Fai prima un backup; password e chiavi dei servizi esterni si scelgono di nuovo;
- **i beneficiari sono spenti**: prima di accenderli senti chi segue la privacy. Si parte dal solo codice e dal solo amministratore; per gli altri ci sono le cariche «Referente dei beneficiari» e «Addetto ai servizi»;
- **un nuovo comando nello scheduler**, `esportazioni:pulisci` ogni ora: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.10.0

È una versione funzionale, con 7 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **i testi pronti sono bozze**: delibere, comunicazioni e regolamenti delle lotterie vanno riletti con lo statuto, il Comune o il consulente;
- **infortuni e controlli riservati** li vede all'inizio solo l'amministratore. Per gli altri ci sono le cariche «Referente degli infortuni» e «Referente dei controlli»; i ruoli personalizzati vanno ricontrollati. I dati degli infortuni sono cifrati con la `APP_KEY` e si cancellano dieci anni dopo la chiusura; gli allegati restano sul disco privato, non cifrati;
- **la conservazione dei dati non cancella nulla da sola**: si scelgono i mesi, una volta al mese arriva un avviso e una persona conferma l'elenco. Chi è cessato senza una data registrata resta fuori finché non la scrivi in Cessazioni. Fai prima un backup;
- **le risposte ai moduli online** si cancellano dopo 365 giorni, o dopo il tempo scelto per ogni modulo;
- **le email verso indirizzi inesistenti** si fermano da sole dopo gli errori del server di posta; le convocazioni di assemblea partono comunque;
- **quattro nuovi comandi nello scheduler** (`abilitazioni:promemoria`, `infortuni:cancella-vecchi`, `moduli:cancella-risposte`, `privacy:controlla-conservazione`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.9.0

È una versione funzionale, con 5 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **tutto è spento**: corsi senza modalità sportiva, area dell'istruttore, iscrizioni online, prenotazione degli spazi e scheda dei minori si accendono uno per uno;
- **la scheda dei minori contiene dati sulla salute**: prima di accenderla senti chi segue la privacy e ricontrolla le tutele registrate. Un istruttore la apre solo se lo autorizzi dalla sua scheda. I dati sono cifrati con la `APP_KEY`: se la perdi non si leggono più;
- **un permesso nuovo**: «Schede riservate dei minori» all'inizio è solo dell'amministratore e si affida con la carica «Referente dei minori». Il modulo di permessi degli istruttori si chiama ora «Istruttori, docenti e compensi». I ruoli personalizzati vanno ricontrollati;
- **per gli spazi a pagamento** la natura fiscale dell'incasso va decisa con il consulente; i rimborsi sono manuali;
- **quattro nuovi comandi nello scheduler** (`corsi:libera-posti`, `spazi:prenotazioni`, `minori:cancella-schede`, `convocazioni:promemoria`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.8.0

È una versione funzionale, con 8 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **quasi tutto è spento**: bonifico con QR, riduzioni, decadenza per morosità, commissioni dei pagamenti online e acconto si attivano dalle loro pagine. Senza regole gli importi non cambiano;
- **la decadenza per morosità segue lo statuto**: scrivi le sue regole prima di accenderla; il gestionale prepara preavviso e bozza, decide l'organo competente;
- **le commissioni online** si contano dalla data che scegli. Quella di Satispay si ricava dall'importo accreditato;
- **con l'acconto** il biglietto arriva dopo il saldo, i rimborsi sono manuali e nessuna prenotazione si annulla da sola. Per gite con pernottamento chiedi quali regole valgono;
- **l'esercizio non solare** va concordato con il consulente: compensi sportivi, donazioni, cinque per mille e IVA restano per anno solare, e con un esercizio chiuso il mese non si cambia più;
- **un nuovo comando nello scheduler**, `pagamenti:commissioni` ogni ora: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.7.0

È una versione funzionale, con 9 migration che aggiungono tabelle e colonne e rendono facoltativa l'email dei soci; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **soglie di legge ed elenchi per la Trasparenza vanno riletti con il consulente**: il gestionale fa i conti con i dati che trova e indica la norma, non dà un parere. Niente va sul sito senza la tua conferma;
- **un anno chiuso non si modifica più**: movimenti, giustificativi e saldi restano fermi finché l'amministratore o il presidente non lo riapre scrivendo il motivo;
- **i movimenti già registrati si assegnano ai conti a mano**, un metodo di pagamento alla volta, da Economia → Conti e casse;
- **l'accesso con un link via email è spento**: si attiva in Configurazioni → Accesso dei soci. Chi usa la stessa casella di un altro socio può entrare al suo posto;
- **un nuovo comando nello scheduler**, `iscrizioni:promemoria` alle 8:20: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.6.1

Aggiornamento di sicurezza, senza migration: cambiare o reimpostare la password dello staff chiude ora tutti gli altri accessi aperti, anche con le sessioni su file. Chi ha cambiato la password dal suo ultimo accesso dovrà accedere di nuovo. Dettagli nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.6.0

È una versione funzionale, con 14 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **i dati fiscali vanno fatti verificare al consulente** prima dell'uso reale: regime, bollo e ritenute delle fatture elettroniche, voci del rendiconto per cassa, file per il 730 precompilato (da controllare anche con il software dell'Agenzia delle entrate);
- **le fatture si inviano a mano**: il gestionale scarica il file XML, da caricare sul portale «Fatture e corrispettivi»;
- **alcune funzioni richiedono un contratto o un account dell'associazione**: addebiti SEPA (contratto SDD e codice creditore), Satispay Business, wallet Apple e Google, SMS con Twilio. Finché non si configurano restano spente;
- **le donazioni ricorrenti** funzionano solo con Stripe e nascono spente: prima si aggiungono al webhook gli eventi `invoice.paid` e `customer.subscription.deleted`, poi si attivano in Impostazioni pagamenti;
- **un nuovo comando nello scheduler**, `satispay:ricontrolla` ogni dieci minuti: con il cron di `schedule:run` già attivo non c'è niente da configurare;
- **i ruoli personalizzati vanno ricontrollati**: l'aggiornamento esegue da solo `migrate` e `app:aggiorna-permessi`, che porta i permessi dei moduli nuovi.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.5.3

Due migration, eseguite dall'aggiornamento, aggiungono una tabella e una colonna; nessuna nuova variabile di configurazione. Un account verificato può ora seguire i soci minorenni di cui è tutore: la segreteria registra il rapporto da Account frontend → Gestisci tutele. La nota per la detrazione sportiva non compare più sulle ricevute pagate in contanti, qualunque cosa dicano le impostazioni salvate; quelle già emesse restano come sono. Eliminare un'associazione non disattiva più il super admin collegato: chi è già rimasto chiuso fuori rientra con `php artisan admin:recupera-accesso <email> --riattiva`. Corregge anche un avviso di sicurezza su league/commonmark. Dettagli nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.5.2

Nessuna modifica all'applicazione e nessuna migration: corregge solo lo script con cui si pubblicano le release. Chi è sulla 0.5.1 può aggiornare o restare dov'è. Dettagli nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.5.1

Aggiornamento di sicurezza, senza migration: porta Laravel Fortify alla 1.45 per due avvisi sul login. Le versioni 0.5.1 e 0.5.2 possono stampare la nota per la detrazione sportiva anche sui pagamenti in contanti. Per queste versioni, escludi i contanti in Configurazioni → Ricevute e fisco. Dettagli nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.5.0

Porta la modalità ASD/SSD (issue #83), con 32 migration che aggiungono solo colonne e tabelle. Prima di aggiornare, tieni presente che:

- **la modalità nasce spenta per tutte le associazioni**: finché resta spenta, menu, check-in, quote, ricevute, prima nota, report e dashboard si comportano come prima;
- **l'aggiornamento esegue da solo** `migrate` e `app:aggiorna-permessi`, che porta i nuovi moduli di permessi "Corsi, abbonamenti e carnet" e "Istruttori e compensi"; i ruoli personalizzati vanno ricontrollati;
- **due nuove attività nello scheduler**, `carnet:aggiorna-stati` alle 6:30 e i promemoria dei certificati medici in quella delle 7:45: con il cron di `schedule:run` già attivo non c'è niente da configurare;
- **i moduli pubblici con il certificato medico** richiedono un limite di upload di PHP di almeno 10 MB;
- **valori fiscali e soglie da far verificare al consulente**, se si accende la modalità: età e testo della nota per la detrazione, codici di esenzione e IVA detraibile delle categorie commerciali, soglie dei compensi degli istruttori e numerazione delle ricevute con la stagione sportiva.

I dettagli per chi aggiorna sono in [docs/AGGIORNAMENTI.md](docs/AGGIORNAMENTI.md); l'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.4.0

È una versione funzionale, con 22 migration. Prima di aggiornare, tieni presente che:

- **l'aggiornamento esegue da solo** `migrate`, `app:allinea-schema`, `app:aggiorna-permessi`, `app:sincronizza-template-email` e `soci:rielabora-foto`; chi aggiorna a mano li lancia nello stesso ordine;
- **la pagina dello scanner non è più aperta a tutti**: servono i nuovi permessi di check-in o quelli sugli eventi o sulle tessere, e il Volontario non la vede più; arrivano il ruolo **Addetto check-in** e il modulo **Presenze in sede**, e i ruoli personalizzati vanno ricontrollati;
- **le foto dei soci vengono rielaborate** (ritaglio 4:5, niente EXIF e GPS) e l'estensione PHP `exif` entra tra i requisiti;
- **`public/robots.txt` ora lo genera l'applicazione** con la sitemap: l'aggiornamento cancella il vecchio file solo se non l'avevi personalizzato, altrimenti va tolto a mano;
- **il cron resta consigliato**: senza, le attività partono dalle visite al sito solo con PHP-FPM o LiteSpeed; la stampa massiva oltre le 500 tessere passa dalla coda `stampa`, quindi cron e worker vanno lanciati con `--queue=default,stampa`, e un `DB_QUEUE_RETRY_AFTER` fissato nel `.env` va portato almeno a 360;
- **log email, accessi falliti e presenze in sede hanno una durata massima**, applicata ogni notte;
- **la ricerca per CAP** usa i CAP di GeoNames inclusi nel dataset; CAP propri si aggiungono con `php artisan app:comuni-aggiorna --cap=/percorso/cap.csv`, da rilanciare dopo ogni aggiornamento. Chi rigenera il dataset da ISTAT e GeoNames aggiunge anche `--cap` per non perdere i propri CAP.

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

---

## Pubblicare una versione

1. Se ci sono migration nuove: `php artisan installer:genera-schema` (il test `SchemaSqlTest` fallisce altrimenti).
2. Aggiorna `VERSION` (semver; con `-rc.N` è una prerelease, proposta solo alle installazioni con `UPDATE_CHANNEL=rc`), committa e pusha.
3. `bash bin/create-release.sh X.Y.Z`: controlla il tree, crea e pusha il tag, aspetta la GitHub Action `release.yml` (che costruisce il pacchetto con `bin/build-release.sh` su PHP 8.4 e lo carica nella release con lo SHA256) e verifica asset, checksum e digest.

Il pacchetto si può costruire anche in locale con `bash bin/build-release.sh`.

---

## Architettura

| Aspetto | Implementazione |
|---|---|
| **Multi-tenancy** | Trait `BelongsToAssociazione` → global scope su `associazione_id`; middleware `tenant`; il super admin opera sull'associazione selezionata; perimetro per sede con scope dedicato |
| **Chiavi** | UUID (`HasUuids`) su tutte le entità di dominio |
| **Autenticazione** | Fortify + 2FA per gli amministratori (`utenti`); guard `socio` per l'area soci; guard `account` per il frontend pubblico; Sanctum e chiavi API per le API |
| **Autorizzazione** | Policy + permessi per modulo e azione (spatie/permission) con ruoli di piattaforma (`super_admin`, `admin_associazione`, `operatore`) e ruoli dell'associazione |
| **Audit** | spatie/activitylog sui modelli, registro degli accessi, registro delle modifiche |
| **Frontend pubblico** | Per associazione su `/a/{slug}`, risolto da `RisolviTenantPubblico` senza sessione admin; moduli pubblici configurabili |
| **Pagamenti** | Interfaccia `Pagabile` (quote, prenotazioni, donazioni) con webhook per gateway |
| **Installer** | `EnsureInstalled` (prepend al gruppo web) + `InstallerService`: schema SQL iniettato via PDO, lock, marcatore del wizard legato al browser |
| **Updater** | `UpdateService`: release GitHub, digest, preflight, backup, copia, orfani, rollback; `DumpDatabasePhp` come backup senza `mysqldump` |
| **Code & scheduler** | Driver `database`; scheduler in `routes/console.php` monitorato (schedule-monitor) |

Convenzioni: rotte per modulo in `routes/modules/`, controller in `app/Http/Controllers/<Modulo>/`, validazione con Form Request, viste sul design system condiviso (Bootstrap 5.3, tema chiaro/scuro). Specifiche dei moduli in [docs/specs](docs/specs).

A colpo d'occhio: **113 modelli**, **200 controller**, **745 rotte**, **108 migration**, **35 comandi artisan**, **oltre 3.300 test PHPUnit**, **115 test E2E**.

### Stack e librerie

**Laravel 13 · PHP 8.4–8.5 · MySQL 8** (test su SQLite in memoria). Fortify, Sanctum, Scout, spatie (permission, activitylog, backup, medialibrary, query-builder, data, settings, csp, honeypot, health, schedule-monitor, personal-data-export), Formello, maatwebsite/excel, barryvdh/laravel-dompdf, chillerlan/php-qrcode, propaganistas/laravel-phone, robertogallea/laravel-codicefiscale, mews/purifier, dedoc/scramble, stripe/stripe-php, srmklive/paypal; in sviluppo larastan, shipmonk/dead-code-detector, pint, debugbar.

---

## Sviluppo e test

```bash
php artisan test            # oltre 3.300 test PHPUnit (SQLite in memoria)
npm run test:e2e            # 115 test E2E Playwright (DB dedicato, server automatico)
composer analyse            # phpstan: larastan livello 5 + rilevatore di codice morto, zero errori
vendor/bin/pint             # stile del codice
```

La suite comprende **60 percorsi reali** (`tests/Feature/Percorsi`): ogni test segue passo per passo quello che succede davvero in un'associazione, con più richieste HTTP fatte da attori diversi (richiedente sul sito, admin, operatore di sede, socio, volontario, scheduler): adesione e account, tesseramento e rinnovi, struttura e permessi, eventi, comunicazione e operatività, campi personalizzati e moduli.

I test che toccano un MySQL reale (iniezione dello schema, dump PHP) si attivano con una variabile:

```bash
INSTALLER_TEST_MYSQL_DSN="mysql://utente:password@127.0.0.1:3306/gestione_installer_test" php artisan test --filter=Mysql
```

L'aggiornamento vero parte da due pacchetti: il primo viene installato su un database vuoto e aggiornato al secondo, poi il secondo si aggiorna alla patch successiva con il sito interrogato durante la manutenzione (503, mai 500):

```bash
INSTALLER_TEST_MYSQL_DSN="mysql://utente:password@127.0.0.1:3306/gestione_installer_test" UPDATE_E2E_PACCHETTO_DA=/percorso/gestionale-associazioni-v0.1.0.zip UPDATE_E2E_PACCHETTO_A=/percorso/gestionale-associazioni-v0.2.0.zip php artisan test --filter=AggiornamentoPacchettiRealiTest
```

Analisi statica: [docs/ANALISI-STATICA.md](docs/ANALISI-STATICA.md).

### Controlli automatici (CI)

Ogni pull request verso `main` (e ogni push su `main`) passa dai workflow in `.github/workflows`, sul modello di Pinakes:

| Workflow | Cosa verifica |
|---|---|
| **Qualità del codice** | `composer validate --strict` e `composer audit`, Pint, PHPStan, compilazione di viste/rotte/config, PHPUnit su PHP 8.4 e 8.5, build Vite, `npm audit`, pacchetto di release costruito e controllato come al tag |
| **Compatibilità database** | migration su database vuoto e test MySQL reali (schema dell'installer, dump PHP) su MySQL 5.7, 8.0, 8.4, 9.6 e MariaDB 10.11, 11.4; su MySQL 9.6 `schema.sql` rigenerato deve coincidere con quello committato |
| **Aggiornamento** | il pacchetto pubblicato di v0.1.0 installato su MySQL 8.4 e aggiornato al pacchetto del commit, poi alla patch successiva: dati, upload e `.env` intatti, migration complete, sito in 503 durante la manutenzione |
| **E2E** | suite Playwright completa su MySQL 8.4 e Chromium, con report e tracce come artifact se fallisce |
| **Sicurezza e supply chain** | zizmor, actionlint, yamllint, ShellCheck; dependency review delle PR; gitleaks su tutta la storia (`.gitleaks.toml`); Trivy |
| **CodeQL** | JavaScript dell'applicazione e workflow GitHub Actions (PHP è coperto da PHPStan) |
| **Pullfrog** | review su richiesta (`workflow_dispatch`), in sola lettura |

Le action sono fissate per SHA e nessun checkout conserva le credenziali; i workflow settimanali (database, sicurezza, CodeQL) girano anche senza commit, perché cambiano le immagini e le CVE.

---

## Sicurezza e privacy

- Nessun dato dell'installazione nel repository: `.env` ignorato, il pacchetto di release non contiene `.env`; il wizard lo crea in produzione (`APP_DEBUG=false`).
- Il wizard non sovrascrive mai un database già installato; a schema installato lo step admin resta al browser che ha avviato l'installazione; la creazione del super admin chiude `/install` nella stessa richiesta.
- Export CSV/Excel protetti dalla formula injection, CSP, honeypot, blocco dei tentativi di accesso con audit per associazione, 2FA.
- Export dei dati personali e cancellazione dell'account (GDPR) dall'area riservata, con anonimizzazione e rimozione dei dati non ancora approvati.
- Backup del database prima di ogni aggiornamento; backup pianificati con spatie/laravel-backup.

---

## Licenza

[MIT](LICENSE).

Nel dataset dei comuni (`resources/data/comuni.json`) nomi, sigle e codici catastali vengono dall'[elenco dei comuni ISTAT](https://www.istat.it/classificazione/codici-dei-comuni-delle-province-e-delle-regioni/) (licenza CC BY 3.0 IT) e i CAP da [GeoNames](https://www.geonames.org/), licenza [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). I dati dei CAP sono forniti così come sono, senza garanzia di completezza: Poste Italiane non pubblica l'elenco ufficiale.
