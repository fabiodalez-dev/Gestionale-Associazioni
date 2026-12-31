#!/bin/sh
# Avvio del container: prepara il volume di storage, controlla la
# configurazione, se richiesto aggiorna il database e lancia il comando.
set -eu
cd /var/www/html

if [ "${APP_KEY:-}" = "" ]; then
    echo "Manca APP_KEY. Generane una e mettila nel file .env accanto a docker-compose.yml:" >&2
    echo '  echo "APP_KEY=base64:$(openssl rand -base64 32)"' >&2
    exit 1
fi

# Un volume nuovo è vuoto, e uno montato da una cartella può essere di un altro utente
if ! mkdir -p storage/app/private storage/app/public storage/app/media-private storage/app/purifier storage/app/updates \
    storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/media-library/temp \
    || [ ! -w storage ] || [ ! -w storage/app ] || [ ! -w storage/framework/views ]; then
    echo "La cartella storage non è scrivibile dall'utente $(id -u):$(id -g). Sull'host: chown -R $(id -u):$(id -g) CARTELLA" >&2
    exit 1
fi

# Le pagine compilate sono della versione precedente dell'immagine
versione="$(cat VERSION)"
if [ "$(cat storage/framework/views/.versione 2>/dev/null || true)" != "$versione" ]; then
    find storage/framework/views -name '*.php' -delete || true
    echo "$versione" > storage/framework/views/.versione
fi

# Solo nel container del sito (AUTO_MIGRATE lì), e solo se l'app è installata
if [ "${AUTO_MIGRATE}" = "true" ] && [ -f storage/app/installed.lock ]; then
    aggiorna-database
elif [ ! -f storage/app/installed.lock ]; then
    echo "App non ancora installata: docker compose exec app php artisan app:installa" >&2
    # Senza tabelle, coda e attività programmate darebbero solo errori: aspettano
    case "$*" in
        *queue:work* | *schedule:work*)
            while [ ! -f storage/app/installed.lock ]; do sleep 3; done
            ;;
    esac
fi

exec "$@"
