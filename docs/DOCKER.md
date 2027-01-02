# Installazione con Docker

L'immagine `ghcr.io/fabiodalez-dev/gestionale-associazioni` contiene Apache con PHP 8.4 e il gestionale, per `amd64` e `arm64`. Gira con un utente senza privilegi (`www-data`, 33), risponde sulla porta 8080 e non cambia mai il proprio codice: i dati stanno nel volume `storage` e nel database.

| Tag | Cosa segue |
|---|---|
| `v0.26.0` (o `0.26.0`) | quella versione, per sempre: consigliato |
| `0.26` | le correzioni della 0.26 |
| `latest` | l'ultima versione stabile |

## Installare

Servono Docker con Compose e un proxy che metta HTTPS (Caddy, Nginx, Traefik o un tunnel).

1. In una cartella nuova scarica i due file della versione che vuoi installare:

   ```bash
   curl -fsSLo docker-compose.yml https://raw.githubusercontent.com/fabiodalez-dev/Gestionale-Associazioni/main/docker-compose.yml
   curl -fsSLo .env https://raw.githubusercontent.com/fabiodalez-dev/Gestionale-Associazioni/main/docker/esempio.env
   chmod 600 .env
   ```

2. In `.env` compila le variabili obbligatorie: `VERSIONE`, `APP_URL`, `APP_KEY`, `DB_PASSWORD` e `BACKUP_ARCHIVE_PASSWORD`. Accanto a ognuna c'è il comando per generarla.
3. Avvia e installa. Il comando chiede il nome dell'associazione, i tuoi dati e la password:

   ```bash
   docker compose up -d --wait
   docker compose exec app php artisan app:installa
   ```

4. Punta il proxy su `127.0.0.1:8080` e scrivi il suo indirizzo in `TRUSTED_PROXIES` (vedi [Dietro un reverse proxy](INSTALLER.md#dietro-un-reverse-proxy)). Per un proxy sull'host è l'indirizzo del gateway della rete di Docker: `docker network inspect gestionale_default --format '{{(index .IPAM.Config 0).Gateway}}'`.

La pagina `/install` nel container è spenta: chi trovasse il sito prima di te non può installarlo al tuo posto.

## I servizi

| Servizio | Cosa fa |
|---|---|
| `app` | il sito |
| `scheduler` | promemoria, scadenze, backup e webhook, al posto del cron |
| `worker` | email in coda, stampa delle tessere e lavori lunghi |
| `database` | MariaDB 11.8 |

`scheduler` e `worker` aspettano che l'installazione sia finita. Per usare un database che hai già (MySQL dalla 5.7.8, MariaDB dalla 10.2.7) in `docker-compose.yml` togli il servizio `database` e le tre righe `depends_on` in alto, poi scrivi in `.env` `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` e `DB_PASSWORD`. Il database deve essere vuoto.

## Configurazione

Tutto passa dalle variabili d'ambiente: nel container non c'è un file `.env` e la pagina «Impostazioni di sistema» le mostra in sola lettura. I pulsanti di prova per email e database usano la configurazione in uso. Dopo una modifica: `docker compose up -d`. In `.env` un valore con `$`, `#` o spazi va tra apici singoli, se no arriva diverso.

| Variabile | Obbligatoria | A cosa serve |
|---|---|---|
| `APP_KEY` | sì | cifra credenziali e sessioni. Non cambiarla mai |
| `APP_URL` | sì | indirizzo pubblico, con `https://` |
| `DB_PASSWORD` | sì | password del database |
| `BACKUP_ARCHIVE_PASSWORD` | sì | cifra gli archivi di backup |
| `VERSIONE` | consigliata | tag dell'immagine |
| `TRUSTED_PROXIES` | con un proxy | indirizzi del proxy, separati da virgole |
| `MAIL_*` | per le email | server di posta della piattaforma |
| `AUTO_MIGRATE` | no | `true` aggiorna il database a ogni avvio di `app` |
| `PHP_MEMORY_LIMIT` | no | memoria massima di PHP (`256M`) |
| `PHP_MEMORY_LIMIT_LAVORI` | no | la stessa per `scheduler` e `worker`, se backup o stampe di molte tessere ne chiedono di più, per esempio `512M` |
| `TZ` | no | ora dei log del container |
| `LOG_LEVEL` | no | quanto scrivere nei log (`warning`) |
| `INDIRIZZO`, `PORTA` | no | dove risponde sull'host (`127.0.0.1`, `8080`) |

Valgono anche tutte le altre di [`.env.example`](../.env.example).

I log si leggono con `docker compose logs -f app`; una copia degli ultimi 14 giorni è in `storage/logs`, con anche quello che scrivono promemoria e backup notturni. Lo stato del container viene da `/up`.

Nei log di `app` il primo indirizzo di ogni riga è quello del proxy; in fondo, tra virgolette, c'è quello del visitatore come lo dichiara il proxy. Serve a capire un problema, non a bloccare qualcuno: chi fa la richiesta può falsificarne una parte. Per Fail2ban c'è il [log di sicurezza](#fail2ban).

**File dei dati in una cartella dell'host.** Al posto del volume puoi usare `./dati:/var/www/html/storage`: la cartella deve essere dell'utente 33 (`sudo chown -R 33:33 dati`), altrimenti il container si ferma e lo dice.

**Plugin.** Metti le cartelle dei [plugin](PLUGIN.md) in `./plugins` e togli il commento alla riga corrispondente in `docker-compose.yml`. Dopo averne aggiunto o aggiornato uno: `docker compose restart app scheduler worker`, perché il codice già letto resta in memoria.

## Cloudflare Tunnel

`cloudflared` può stare in un container accanto agli altri. Crea `docker-compose.override.yml` accanto a `docker-compose.yml` e scrivi `TUNNEL_TOKEN` nel file `.env`:

```yaml
services:
  cloudflared:
    image: cloudflare/cloudflared:latest
    restart: unless-stopped
    command: tunnel run
    environment:
      TUNNEL_TOKEN: ${TUNNEL_TOKEN:?scrivi TUNNEL_TOKEN nel file .env}
```

1. Nel pannello di Cloudflare il servizio del tunnel è `http://app:8080`.
2. In `TRUSTED_PROXIES` metti la rete di Docker e non l'indirizzo del container, che può cambiare:

   ```bash
   docker network inspect gestionale_default --format '{{(index .IPAM.Config 0).Subnet}}'
   ```

3. Dopo `docker compose up -d` apri «Impostazioni di sistema → Sistema»: deve mostrare il tuo indirizzo IP e la connessione in HTTPS. `CF-Connecting-IP` non serve: l'app legge `X-Forwarded-For`.

Con i piani Free e Pro Cloudflare rifiuta le richieste sopra i 100 MB e chiude quelle senza risposta dopo circa 100 secondi. I caricamenti normali ci stanno; «Importa un'associazione» può superarli.

## Importare un'associazione grande

Il modulo «Importa un'associazione» manda tutte le parti in una sola richiesta: la loro **somma** deve stare nei 72 MB di PHP, e nei 100 MB di Cloudflare se c'è. Per archivi più grandi copia i file nel container, dalla cartella in cui stanno:

```bash
tar -cf - parte-*.zip | docker compose exec -T app sh -c 'd=storage/app/private/importa-associazione; mkdir -p "$d" && tar -C "$d" -xf -'
```

Adatta `parte-*.zip` ai nomi dei tuoi file, poi ricarica la pagina di importazione: li trova già lì.

## Fail2ban

Il [log di sicurezza](FAIL2BAN.md) è spento: si accende con `SECURITY_LOG_ENABLED=true` nel file `.env`, dopo aver impostato `TRUSTED_PROXIES`. Fail2ban gira sull'host e deve leggere `storage/logs/sicurezza.log`: è più comodo se i dati stanno in una cartella dell'host, come spiegato in [Configurazione](#configurazione). Non usare i log di Apache. Dietro un tunnel il blocco sul firewall dell'host non ha effetto: vedi [Dietro Cloudflare](FAIL2BAN.md#dietro-cloudflare).

## Chi non riesce a entrare

```bash
docker compose exec app php artisan admin:recupera-accesso                       # elenco degli amministratori
docker compose exec app php artisan admin:recupera-accesso EMAIL                 # link per una nuova password
docker compose exec app php artisan admin:recupera-accesso EMAIL --azzera-2fa    # telefono e codici di recupero persi
```

Se c'è un altro amministratore, il doppio fattore si azzera anche dal pannello: «Utenti Amministratori» o «Ruoli e permessi».

## Aggiornare

Il pulsante in «Aggiornamenti» non c'è, e il server rifiuta anche le richieste dirette: il codice sta nell'immagine. La pagina avvisa lo stesso quando esce una versione nuova e dice quale tag usare.

1. Fai un backup e copialo fuori dal server:

   ```bash
   docker compose exec app php artisan backup:run --disable-notifications
   ```

2. Cambia `VERSIONE` nel file `.env`. Riporta nel tuo `docker-compose.yml` le novità di quello pubblicato con la versione nuova: senza, le variabili aggiunte dopo, come `PHP_MEMORY_LIMIT_LAVORI`, non hanno effetto.
3. Ricrea i container e aggiorna il database:

   ```bash
   docker compose pull
   docker compose up -d --wait
   docker compose exec app aggiorna-database
   ```

Con `AUTO_MIGRATE=true` l'ultimo comando non serve: lo fa `app` prima di aprire il sito. È spento perché le modifiche al database non si annullano: meglio decidere quando farle.

**Tornare indietro** vuol dire rimettere la `VERSIONE` di prima e il database del backup: una versione vecchia non lavora sul database di una nuova.

## Backup

Lo `scheduler` fa ogni notte il backup completo in `storage/app/private`, come descritto in [BACKUP.md](BACKUP.md). Due differenze:

- l'archivio **non contiene la configurazione**, che sta nel file `.env` accanto a `docker-compose.yml`: conservane una copia fuori dal server. Senza `APP_KEY` le credenziali cifrate non si leggono più, senza `BACKUP_ARCHIVE_PASSWORD` l'archivio non si apre;
- il volume sta sullo stesso server: attiva la copia su FTP, SFTP o S3 dalla pagina «Backup», oppure copia l'archivio con `docker compose cp app:/var/www/html/storage/app/private ./copia`.

## Passare da un hosting a Docker, o ripristinare un backup

Il punto di partenza è un backup completo. Fai prima una prova, con il gestionale di prima ancora acceso: **fermati prima dell'ultimo comando del punto 4**. Senza `scheduler` e `worker` promemoria e email in coda non partono, e i soci non li ricevono due volte. Non basta `MAIL_MAILER=log`: le associazioni possono avere un server di posta proprio, che torna con il database. Nel passaggio vero **spegni il cron e chiudi il gestionale di prima** (`php artisan down`) subito dopo l'ultimo backup: quello che si scrive dopo non passa di là.

**Se su questo server c'è già il gestionale in Docker**, un'altra cartella non basta a separarli: container e volumi hanno lo stesso nome, e la seconda installazione scriverebbe sui dati della prima. Per una prova accanto a quella vera, prima di avviare scrivi nel `.env` della prova un nome e una porta diversi:

```bash
COMPOSE_PROJECT_NAME=gestionale-prova
PORTA=8081
```

**Se invece quella che c'è va sostituita** (una prova finita, o l'installazione da ripristinare), svuotala prima di cominciare: importare sopra i dati di prima li mescola. Copia fuori l'archivio che ti serve e il file `.env`, controlla che l'archivio si apra, controlla con `docker compose ls` di essere su quella giusta, e solo allora lancia `docker compose down --volumes`: cancella il database, i file caricati **e i backup** di quell'installazione.

1. Aggiorna il gestionale di prima alla stessa versione dell'immagine, poi scarica un backup completo e [aprilo](BACKUP.md#ripristino). Servono il file in `db-dumps/` e la cartella `storage/app`: stanno sotto il percorso completo che avevano sul vecchio server.
2. Prepara `docker-compose.yml` e `.env` come in [Installare](#installare), ma **senza lanciare `app:installa`**. Dal `.env` di prima riporta `APP_KEY` e `BACKUP_ARCHIVE_PASSWORD`, identiche, e tutte le altre che avevi cambiato: posta, accesso con Google o OpenID Connect, `AUTH_SOLO_SSO`, registrazione delle associazioni. Una che manca torna al valore di partenza, e per esempio riapre l'accesso con password. Non riportare le `DB_*` e quelle con percorsi del vecchio server; `DB_PASSWORD` è nuova.
3. Avvia il sito, che è ancora vuoto, e importa il database e i file. I due percorsi sono quelli del tuo archivio:

   ```bash
   docker compose up -d --wait app
   gunzip -c ARCHIVIO/db-dumps/*.sql.gz | docker compose exec -T database sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"'
   tar -C ARCHIVIO/PERCORSO/storage/app -cf - . | docker compose exec -T app tar -C storage/app -xf -
   ```

4. Porta il database alla versione dell'immagine:

   ```bash
   docker compose exec app aggiorna-database
   ```

   Solo nel passaggio vero, avvia anche promemoria, backup ed email:

   ```bash
   docker compose up -d --wait
   ```

5. Controlla come al punto 8 del [ripristino](BACKUP.md#ripristino). In una prova salta il backup finale: senza `scheduler` non può partire, ed è giusto così. Dopo il passaggio vero il gestionale di prima resta spento: con tutti e due accesi le email partono doppie.

I plugin non sono in `storage/app`: copia le loro cartelle come spiegato in [Configurazione](#configurazione).

## Costruire l'immagine

```bash
docker build -t ghcr.io/fabiodalez-dev/gestionale-associazioni:prova .
bash .github/prova-docker.sh prova
```

Il secondo comando installa, usa, aggiorna e ripristina da un backup un gestionale vuoto con il `docker-compose.yml` dell'esempio, e poi cancella tutto. È la stessa prova che gira nella CI prima di pubblicare. Chi pubblica un'immagine propria imposta `UPDATE_IMMAGINE` con il suo nome: è quello che la pagina «Aggiornamenti» suggerisce.

Con backup gestiti dall’infrastruttura, imposta `BACKUP_PIANIFICATO_ATTIVO=false` nel file `.env`. I backup manuali restano disponibili. Includi il dump del database (`mariadb-dump --single-transaction`), il file `.env` e la directory `storage/app` nel backup esterno.
