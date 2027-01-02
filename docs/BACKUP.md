# Backup e ripristino

## Che cosa si salva e quando

| Che cosa | Quando | Dove |
|---|---|---|
| Backup completo: database, file caricati, `.env`, codice | ogni notte alle 2 (ora UTC), con il cron | `storage/app/private/<nome app>/AAAA-MM-GG-HH-MM-SS.zip` |
| Backup completo chiesto dalla pagina Backup | entro un minuto o due, con il cron | stessa cartella |
| Solo database, prima di un aggiornamento | a ogni aggiornamento | stessa cartella, con `-solo-database` in fondo al nome; se il backup non riesce, `storage/app/private/aggiornamenti/db-*.sql.gz` |

Gli archivi `.zip` si cancellano dopo 7 giorni. Il database si legge con `mysqldump`; dove manca, o dove l'hosting non permette di lanciare programmi, lo scrive il gestionale in PHP (`app/Services/Backup/DumpDiRiserva.php`). Il file ha lo stesso uso, ma il dump in PHP legge le tabelle una dopo l'altra: è meglio che gli utenti non lavorino in quel momento.

Senza cron non si fanno backup: una richiesta web non dura abbastanza. La dashboard del super admin avvisa quando l'ultimo backup completo ha più di tre giorni.

Dentro l'archivio **non** ci sono `vendor/`, `public/build/`, i log e le cache: arrivano dal pacchetto della versione.

## Copia automatica su uno spazio esterno

Da **Amministrazione → Backup → Copia fuori dal server** ogni nuovo archivio `.zip` viene copiato anche su uno spazio SFTP, FTP o compatibile S3. È spenta finché la prova del collegamento non riesce.

- **Solo archivi cifrati.** Senza la password degli archivi la copia non si accende, e un archivio non cifrato non parte. I dump `.sql.gz` degli aggiornamenti non sono cifrati e restano sul server.
- **SFTP.** Alla prima prova la pagina mostra l'impronta del server (`SHA256:…`): confrontala con quella pubblicata dal fornitore. Se poi cambia, la copia si ferma prima di mandare la password. Si entra con utente e password, non con una chiave.
- **FTP.** Serve l'estensione `ftp` di PHP. Con FTPS il collegamento è cifrato, ma PHP non controlla il certificato: SFTP e S3 sono più sicuri.
- **S3.** Solo `https`, con l'indirizzo nella forma `server/bucket`. Un archivio può arrivare a 5 GB. Bastano i permessi per scrivere, leggere, elencare e cancellare in quel bucket.
- **Indirizzi interni.** Il server deve avere un indirizzo pubblico: la rete interna dell'hosting non si raggiunge da qui.
- **Copie da tenere.** Si contano a parte quelle complete e quelle con il solo database. Si cancellano solo i file con il nome dei nostri backup, dentro la cartella `gestionale-…` mostrata nella pagina.
- **Errori.** La copia parte dopo il backup, con un comando suo (`backup:copia-fuori`): se non riesce, l'archivio sul server resta. Si riprova tre volte, poi la dashboard avvisa e dalla pagina si può riprovare.

Chi entra nel server può leggere la password dello spazio e cancellare anche le copie. Se il fornitore lo permette, attiva le versioni o il blocco della cancellazione.

## Controllo automatico

La pagina di salute (`/health`, super admin) ha una voce **Backup**. Un programma di monitoraggio può leggere lo stesso risultato da `/health/json`:

1. Genera un valore con `openssl rand -hex 32` e scrivilo in `HEALTH_SECRET_TOKEN` nel file `.env`. Se la configurazione è in cache, esegui `php artisan config:clear`.
2. Chiama `GET /health/json` ogni 5 minuti con l'header `X-Secret-Token`. Ogni richiesta rifà tutti i controlli: più spesso non serve. Il limite è di 30 richieste al minuto per IP.
3. Avvisa se la richiesta fallisce o se un `checkResults[].status` è diverso da `ok` e `skipped`. Il solo codice HTTP non basta: la risposta è `200` anche quando un controllo fallisce.

| Stato del backup | Quando |
|---|---|
| `failed` | nessun backup completo da più di tre giorni |
| `warning` | ultimo backup o copia esterna non riusciti, oppure ultimo backup completo di più di 48 ore fa |
| `ok` | negli altri casi, anche su un'installazione appena fatta |

Per ogni errore (`failed`) parte anche un'email a `HEALTH_TO_ADDRESS` o, se manca, a `BACKUP_NOTIFICATION_MAIL`: al massimo una all'ora, si spegne con `HEALTH_NOTIFICATIONS_ENABLED=false`.

## Che cosa conservare fuori dal server

1. Un backup completo recente, scaricato da **Amministrazione → Backup**. Servono password e codice di verifica, e ogni scarico resta nel registro.
2. La password degli archivi (Impostazioni di sistema → Backup e aggiornamenti). Senza, un archivio cifrato non si apre: nessuno può recuperarla.
3. Il numero di versione del gestionale (Aggiornamenti → Versione installata).

## Ripristino

Con Docker i passi sono diversi: [ripristinare un backup nei container](DOCKER.md#passare-da-un-hosting-a-docker-o-ripristinare-un-backup).

Prova la procedura almeno una volta su uno spazio di prova, prima di averne bisogno.

1. **Apri l'archivio.** Se è cifrato (AES-256) serve [7-Zip](https://www.7-zip.org/) o un programma equivalente: l'estrazione di Windows, di macOS e di molti pannelli non lo apre. I file stanno sotto il percorso completo che avevano sul vecchio server, il database è in `db-dumps/`.
2. **Metti i file del gestionale.** Scarica dalla [pagina delle release](https://github.com/fabiodalez-dev/Gestionale-Associazioni/releases) il pacchetto della **stessa versione** del backup (il file `VERSION` nell'archivio) e copialo nello spazio web. Non aprire ancora il sito e non fare l'installazione guidata.
3. **Riporta configurazione e file caricati.** Dall'archivio copia nella radice `.env` e l'intera cartella `storage/app/`. Il `.env` contiene `APP_KEY`: con una chiave diversa le credenziali cifrate (posta, pagamenti, verifica in due passaggi) non si leggono più.
4. **Ripristina il database.** Crea un database vuoto e importa il file di `db-dumps/`: da phpMyAdmin con «Importa» (accetta anche `.sql.gz`), oppure da terminale con `gunzip -c file.sql.gz | mysql nome_database`. Se è troppo grande per phpMyAdmin, chiedi all'hosting di importarlo.
5. **Correggi `.env`** se sono cambiati nome, utente o password del database (`DB_*`) o l'indirizzo del sito (`APP_URL`).
6. **Togli le cache del vecchio server**, se ci sono: `bootstrap/cache/config.php` e `bootstrap/cache/routes-*.php`.
7. **Ricrea il cron** con il comando mostrato nella dashboard: il percorso può essere cambiato. Se loghi e immagini non si vedono, manca il collegamento `public/storage`: `php artisan storage:link`, oppure «Collegamento simbolico» dal pannello dell'hosting.
8. **Controlla**: accesso, scheda di un socio con la foto, un documento, una ricevuta, l'invio di un'email di prova. Poi fai subito un backup. Se la pagina dice che ce n'è uno in corso, è quello da cui hai ripristinato: il pulsante torna sei ore dopo la sua partenza, e intanto quello della notte si fa lo stesso.

Per tornare indietro dopo un aggiornamento andato male basta il database: il punto 4 con l'archivio `-solo-database` fatto in quel momento, più il pacchetto della versione precedente.

I dati inseriti dopo il backup non tornano. Se nel frattempo qualcuno ha chiesto la cancellazione dei propri dati, va ripetuta.

Con backup gestiti dall’infrastruttura, imposta `BACKUP_PIANIFICATO_ATTIVO=false` nel file `.env`. I backup manuali restano disponibili. Includi il dump del database (`mariadb-dump --single-transaction`), il file `.env` e la directory `storage/app` nel backup esterno.
