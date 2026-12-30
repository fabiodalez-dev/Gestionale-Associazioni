#!/usr/bin/env bash
# Server dedicato alla suite E2E: DB isolato, mail su log, fixture abilitate.
# Le variabili esportate qui VINCONO sul .env (Dotenv non sovrascrive l'ambiente reale).
set -euo pipefail
cd "$(dirname "$0")/../.."

export APP_ENV=local
# E2E_PORT / E2E_DB_DATABASE: solo per eseguire la suite in parallelo ad
# un'altra copia locale (worktree); in CI valgono i default.
E2E_PORT="${E2E_PORT:-8011}"
export APP_URL="http://127.0.0.1:${E2E_PORT}"
export DB_DATABASE="${E2E_DB_DATABASE:-associazione_soci_e2e}"
export MAIL_MAILER=log
export QUEUE_CONNECTION=sync
export CACHE_STORE=file
export SESSION_DRIVER=file
export E2E_FIXTURES=1
# Iscrizione autonoma delle associazioni con approvazione (spec 20)
export REGISTRAZIONE_ASSOCIAZIONI=revisione
# Honeypot attivo ma senza soglia temporale: Playwright compila i form
# più in fretta di un umano e il fake-success renderebbe i test flaky.
export HONEYPOT_SECONDS=0
# Il super admin delle fixture non ha la 2FA: l'obbligo (acceso fuori da
# APP_ENV=testing) lo fermerebbe sul profilo. È coperto dai test PHPUnit.
export SUPER_ADMIN_2FA_OBBLIGATORIA=false
# Senza, la copia dei backup fuori dal server non si configura (spec 54)
export BACKUP_ARCHIVE_PASSWORD=prova-e2e
# Le passkey non valgono su un indirizzo IP: la spec 72 apre il sito da qui
export PASSKEY_URL="http://localhost:${E2E_PORT}"
# Il plugin della guida, acceso e spento dalla spec 64, con un file di stato suo
export PLUGIN_PERCORSO="$PWD/docs/esempi/plugin"
export PLUGIN_STATO="$PWD/storage/app/plugin-e2e.json"
rm -f "$PLUGIN_STATO"
export DEBUGBAR_ENABLED=false
export TELESCOPE_ENABLED=false

php artisan config:clear --quiet || true
# Accesso con Google acceso con credenziali finte (spec 60): Google non si contatta mai
export GOOGLE_LOGIN_CLIENT_ID=prova-e2e.apps.googleusercontent.com
export GOOGLE_LOGIN_DOMAINS=example.com
GOOGLE_LOGIN_CLIENT_SECRET="$(php artisan tinker --execute='echo Crypt::encryptString("prova-e2e");')"
export GOOGLE_LOGIN_CLIENT_SECRET
# Accesso con SSO (spec 68): «.invalid» non esiste mai, il provider risulta spento
export OIDC_LOGIN_ISSUER=https://sso.invalid/faro/
export OIDC_LOGIN_CLIENT_ID=prova-e2e
export OIDC_LOGIN_NAME="Faro ID"
# Symlink public/storage → storage/app/public: serve le immagini caricate via
# medialibrary (es. galleria foto eventi, f.24) dal disco 'public'.
php artisan storage:link --quiet || true
exec php artisan serve --host=127.0.0.1 --port="${E2E_PORT}"
