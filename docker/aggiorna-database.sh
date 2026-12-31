#!/bin/sh
# Passi dopo un cambio di immagine, nello stesso ordine dell'aggiornamento
# in-app (UpdateService::postInstallazione). Migration e permessi devono
# riuscire; gli altri lasciano un avviso e si possono rilanciare.
set -eu
cd /var/www/html

prova() {
    php artisan "$1" --no-interaction || echo "Avviso: «php artisan $1» non riuscito, rilancialo a mano." >&2
}

php artisan migrate --force --no-interaction
prova app:allinea-schema
php artisan app:aggiorna-permessi --no-interaction
prova app:sincronizza-template-email
prova soci:rielabora-foto
prova queue:restart
if [ -f storage/app/plugin.json ]; then
    prova plugin:verifica
fi
