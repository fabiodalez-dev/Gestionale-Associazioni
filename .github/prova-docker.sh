#!/usr/bin/env bash
# Prova l'immagine come la usa chi segue docs/DOCKER.md: compose dell'esempio,
# database vuoto, installazione, riavvio con aggiornamento, ripristino da un backup.
# Uso: bash .github/prova-docker.sh TAG   (immagine già costruita in locale)
set -euo pipefail

export VERSIONE="$1"
IMMAGINE="ghcr.io/fabiodalez-dev/gestionale-associazioni:$VERSIONE"
SITO=http://127.0.0.1:8080
ORIGINE="$(cd "$(dirname "$0")/.." && pwd)"
LAVORO="$(mktemp -d)"
cp "$ORIGINE/docker-compose.yml" "$LAVORO/"
cd "$LAVORO"

passo() { printf '\n==> %s\n' "$*"; }
fallito() { echo "::error::$*" >&2; exit 1; }
nell_app() { docker compose exec -T app "$@"; }
# Legge tutto prima di cercare: «| grep -q» chiude al primo riscontro e, con pipefail,
# il comando a sinistra risulterebbe fallito
contiene() { local testo; testo="$(cat)"; grep -qi -- "$1" <<< "$testo"; }
fine() {
    esito=$?
    [ "$esito" = 0 ] || docker compose logs --no-color --tail 80 app scheduler worker || true
    docker compose down --volumes --timeout 5 > /dev/null 2>&1 || true
    exit "$esito"
}
trap fine EXIT

passo "Senza APP_KEY il container si ferma e dice come farla"
messaggio="$(docker run --rm "$IMMAGINE" 2>&1 && exit 1 || true)"
grep -q 'openssl rand -base64 32' <<< "$messaggio" || fallito "messaggio per APP_KEY mancante: $messaggio"

chiave="base64:$(openssl rand -base64 32)"
passo "Con la cartella dei dati di un altro utente si ferma e dice cosa fare"
messaggio="$(docker run --rm -e APP_KEY="$chiave" --tmpfs /var/www/html/storage:mode=0555 "$IMMAGINE" 2>&1 && exit 1 || true)"
grep -q 'chown -R 33:33' <<< "$messaggio" || fallito "messaggio per i permessi mancante: $messaggio"

# Dal modello che trova chi installa, con i soli valori obbligatori
sed -e "s|^APP_KEY=.*|APP_KEY=$chiave|" -e "s|^VERSIONE=.*|VERSIONE=$VERSIONE|" -e "s|^APP_URL=.*|APP_URL=$SITO|" \
    -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 24)|" -e "s|^BACKUP_ARCHIVE_PASSWORD=.*|BACKUP_ARCHIVE_PASSWORD=$(openssl rand -hex 16)|" \
    "$ORIGINE/docker/esempio.env" > .env
sed -i 's/^PHP_MEMORY_LIMIT=.*/PHP_MEMORY_LIMIT=/; s/^PHP_MEMORY_LIMIT_LAVORI=.*/PHP_MEMORY_LIMIT_LAVORI=320M/' .env

passo "Avvio con il database vuoto"
docker compose up --detach --wait --wait-timeout 240
curl -fsS -o /dev/null "$SITO/up"
[ "$(curl -s -o /dev/null -w '%{http_code}' "$SITO/install")" = 404 ] || fallito "la pagina di installazione è aperta"

passo "Utente, codice in sola lettura, estensioni"
[ "$(nell_app id -u)" = 33 ] || fallito "non gira come www-data"
nell_app sh -c '! touch app/prova 2>/dev/null && ! touch .env 2>/dev/null && [ ! -e .env ]' || fallito "il codice si può scrivere"
docker run --rm --entrypoint sh "$IMMAGINE" -c '! touch app/prova 2>/dev/null' || fallito "il codice è dell'utente che serve le pagine"
for estensione in bcmath curl exif fileinfo ftp gd intl mbstring openssl pcntl pdo_mysql zip 'Zend OPcache'; do
    nell_app php -m | contiene "^$estensione\$" || fallito "manca l'estensione $estensione"
done
nell_app php -r 'exit(function_exists("imagewebp") && function_exists("imagejpeg") && function_exists("imagettftext") ? 0 : 1);' || fallito "gd senza webp, jpeg o caratteri"

passo "Memoria di PHP dal file .env, e indirizzo del visitatore nei log"
memoria() { "$@" php -r 'echo ini_get("memory_limit");'; }
# Vuota nel .env vuol dire il valore di partenza, non un avviso di PHP
[ "$(memoria nell_app)" = 256M ] || fallito "memoria delle pagine: $(memoria nell_app)"
for servizio in scheduler worker; do
    [ "$(memoria docker compose exec -T "$servizio")" = 320M ] || fallito "memoria di $servizio"
done
[ "$(memoria docker run --rm --entrypoint '' "$IMMAGINE")" = 256M ] || fallito "memoria dell'immagine senza compose"
curl -fsS -o /dev/null -H 'X-Forwarded-For: 203.0.113.9' "$SITO/up"
docker compose logs --no-color app | contiene '"203.0.113.9"$' || fallito "nei log manca l'indirizzo dichiarato dal proxy"

passo "Installazione da riga di comando"
password="$(openssl rand -base64 24)"
docker compose exec -T -e INSTALLA_PASSWORD="$password" app php artisan app:installa --no-interaction \
    --associazione='Associazione di prova' --email-associazione=info@example.org --nome=Ada --cognome=Prova --email=admin@example.org
curl -fsS "$SITO/login" | contiene 'name="password"' || fallito "la pagina di accesso non risponde"
nell_app php artisan app:installa --no-interaction | contiene 'già installata' || fallito "si può installare due volte"

passo "Accesso vero, con cookie e protezione dei moduli"
gettone="$(curl -fsS -c biscotti "$SITO/login" | grep -o 'name="_token" value="[^"]*"' | head -1 | cut -d'"' -f4)"
dove="$(curl -sS -b biscotti -c biscotti -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode "_token=$gettone" --data-urlencode email=admin@example.org --data-urlencode "password=$password" "$SITO/login")"
case "$dove" in 302\ */login) fallito "accesso rifiutato: $dove" ;; 302\ *) ;; *) fallito "accesso: $dove" ;; esac

passo "File caricati, aggiornamento in-app spento, backup"
nell_app sh -c 'echo ciao > storage/app/public/prova.txt'
[ "$(curl -fsS "$SITO/storage/prova.txt")" = ciao ] || fallito "i file pubblici non si vedono"
messaggio="$(nell_app php artisan app:aggiorna --force 2>&1 && exit 1 || true)"
grep -q 'cambia il tag' <<< "$messaggio" || fallito "app:aggiorna non si ferma: $messaggio"
uscita="$(nell_app php artisan backup:run --only-db --disable-notifications 2>&1)" || fallito "backup: $uscita"
nell_app sh -c 'ls storage/app/private/*/*.zip' > /dev/null || fallito "nessun archivio di backup"
! contiene 'mysqldump non utilizzabile' <<< "$uscita" || fallito "mysqldump non funziona"
nell_app php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); Illuminate\Support\Facades\Log::error("prova dei log");' > /dev/null 2>&1
nell_app sh -c 'cat storage/logs/laravel-*.log' | contiene 'prova dei log' || fallito "i log non restano in storage/logs"

passo "Parti di un'associazione da importare, copiate come in docs/DOCKER.md"
echo prova > parte-1.zip
echo prova > parte-2.zip
tar -cf - parte-*.zip | docker compose exec -T app sh -c 'd=storage/app/private/importa-associazione; mkdir -p "$d" && tar -C "$d" -xf -'
[ "$(nell_app sh -c 'ls storage/app/private/importa-associazione | tr "\n" " "')" = 'parte-1.zip parte-2.zip ' ] || fallito "le parti non sono arrivate"
nell_app rm -r storage/app/private/importa-associazione

passo "Attività programmate e coda"
docker compose exec -T scheduler php artisan schedule:list > /dev/null
[ "$(docker compose ps --services --status running | sort | tr '\n' ' ')" = 'app database scheduler worker ' ] || fallito "un servizio si è fermato"

passo "Nuovo container con AUTO_MIGRATE: dati al loro posto, database aggiornato"
AUTO_MIGRATE=true docker compose up --detach --wait --wait-timeout 240 --force-recreate app
docker compose logs --no-color app | contiene 'nothing to migrate' || fallito "AUTO_MIGRATE non ha lanciato le migration"
! docker compose logs --no-color app | contiene 'Avviso:' || fallito "un passo dell'aggiornamento non è riuscito"
[ "$(curl -fsS "$SITO/storage/prova.txt")" = ciao ] || fallito "i file sono spariti"
nell_app php artisan admin:recupera-accesso | contiene admin@example.org || fallito "i dati sono spariti"

passo "Backup completo ripristinato in un'installazione nuova, come in docs/DOCKER.md"
nell_app sh -c 'rm -f storage/app/private/*/*.zip'
uscita="$(nell_app php artisan backup:run --disable-notifications 2>&1)" || fallito "backup completo: $uscita"
nell_app php -r '$z = new ZipArchive; $z->open(glob("storage/app/private/*/*.zip")[0]) === true || exit(1); $z->setPassword(getenv("BACKUP_ARCHIVE_PASSWORD")); exit($z->extractTo("/tmp/archivio") ? 0 : 1);' || fallito "l'archivio non si apre"
nell_app tar -C /tmp -cf - archivio | tar -xf -
docker compose down --volumes --timeout 30
COMPOSE_PROJECT_NAME=gestionale-prova docker compose config | contiene 'name: gestionale-prova_storage' || fallito "una prova accanto userebbe i volumi dell'installazione vera"
docker compose up --detach --wait --wait-timeout 240 app
gunzip -c archivio/db-dumps/*.sql.gz | docker compose exec -T database sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"'
tar -C archivio/var/www/html/storage/app -cf - . | docker compose exec -T app tar -C storage/app -xf -
nell_app aggiorna-database > /dev/null
docker compose up --detach --wait --wait-timeout 240
[ "$(curl -fsS "$SITO/storage/prova.txt")" = ciao ] || fallito "i file non sono tornati"
nell_app php artisan admin:recupera-accesso | contiene admin@example.org || fallito "i dati non sono tornati"
nell_app sh -c 'echo ciao >> storage/app/public/prova.txt' || fallito "i file ripristinati non si possono scrivere"

passo "Lo stesso passo a mano, e la fine senza forzare"
nell_app aggiorna-database > /dev/null
inizio=$SECONDS
docker compose stop --timeout 60
[ $((SECONDS - inizio)) -lt 45 ] || fallito "i container non si fermano da soli"
echo "Tutto a posto."
