#!/usr/bin/env bash
# Installa un Authentik vero per tests/Feature/Accesso/AuthentikVeroTest.php.
# Ascolta solo su questa macchina (127.0.0.1:9443) ed è fatto per le prove, non per l'uso.
#
#   bash .github/authentik/avvia.sh CARTELLA     lo avvia; la prima volta prepara tutto
#   source CARTELLA/prove.env                    indirizzo e parole segrete per la prova
#   php artisan test --group=authentik
#   bash .github/authentik/avvia.sh CARTELLA via  toglie contenitori e dati
#
# CONTENITORI=podman usa podman, anche senza privilegi. AUTHENTIK cambia la versione:
# prima serve «via», perché i dati di una non vanno bene per l'altra.
set -euo pipefail

QUI="$(cd "$(dirname "$0")" && pwd)"
mkdir -p "${1:?Manca la cartella in cui tenere certificato e parole segrete}"
CARTELLA="$(cd "$1" && pwd)"
C="${CONTENITORI:-docker}"
AUTHENTIK="${AUTHENTIK:-ghcr.io/goauthentik/server:2026.11.1}"
POSTGRES="${POSTGRES:-docker.io/library/postgres:16-alpine}"
NOMI=(ga-authentik-ricevitore ga-authentik ga-authentik-db)

if [ "${2:-}" = via ]; then
    "$C" rm --force --volumes "${NOMI[@]}" > /dev/null 2>&1 || true
    "$C" volume rm ga-authentik-dati > /dev/null 2>&1 || true
    exit 0
fi

if [ ! -f "$CARTELLA/prove.env" ]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj '/CN=localhost' -addext 'subjectAltName=DNS:localhost' \
        -keyout "$CARTELLA/key.pem" -out "$CARTELLA/cert.pem" 2> /dev/null
    # Nel contenitore legge un altro utente; fuori la cartella resta chiusa
    chmod 700 "$CARTELLA"
    chmod 644 "$CARTELLA/key.pem" "$CARTELLA/cert.pem"
    cat > "$CARTELLA/authentik.env" <<FINE
POSTGRES_USER=authentik
POSTGRES_DB=authentik
POSTGRES_PASSWORD=$(openssl rand -hex 24)
AUTHENTIK_SECRET_KEY=$(openssl rand -hex 32)
AUTHENTIK_BOOTSTRAP_PASSWORD=$(openssl rand -hex 16)
AUTHENTIK_WEB__BASE_URL=https://localhost:9443
AUTHENTIK_WEB__WORKERS=1
AUTHENTIK_POSTGRESQL__HOST=127.0.0.1
AUTHENTIK_DISABLE_UPDATE_CHECK=true
AUTHENTIK_DISABLE_STARTUP_ANALYTICS=true
AUTHENTIK_OUTPOSTS__DISCOVER=false
GA_PROVE_PASSWORD=$(openssl rand -hex 16)
GA_PROVE_SEGRETO=$(openssl rand -hex 32)
FINE
    {
        grep '^GA_PROVE_' "$CARTELLA/authentik.env"
        echo "GA_PROVE_CERTIFICATO='$CARTELLA/cert.pem'"
    } | sed 's/^/export /' > "$CARTELLA/prove.env"
    chmod 600 "$CARTELLA/authentik.env" "$CARTELLA/prove.env"
fi

c_e() { "$C" container inspect "$1" > /dev/null 2>&1; }
if c_e ga-authentik && [ "$("$C" container inspect --format '{{.Config.Image}}' ga-authentik)" != "$AUTHENTIK" ]; then
    echo "C'è già un Authentik di un'altra versione: toglilo con «bash $0 $1 via»" >&2
    exit 1
fi
# Un solo indirizzo di rete per tutti: «localhost» è lo stesso per Authentik, per il database e per la prova
if ! c_e ga-authentik-db; then
    "$C" run --detach --name ga-authentik-db ${OPZIONI:-} --env-file "$CARTELLA/authentik.env" --volume ga-authentik-dati:/var/lib/postgresql/data \
        --publish 127.0.0.1:9443:9443 --publish 127.0.0.1:8089:8089 "$POSTGRES" > /dev/null
else
    "$C" start ga-authentik-db > /dev/null
fi
pronto=
for _ in $(seq 1 60); do
    "$C" exec ga-authentik-db pg_isready --quiet --host 127.0.0.1 --username authentik && { pronto=1; break; }
    sleep 2
done
[ -n "$pronto" ] || { echo "Il database di Authentik non parte" >&2; "$C" logs --tail 30 ga-authentik-db >&2; exit 1; }

if ! c_e ga-authentik; then
    "$C" run --detach --name ga-authentik ${OPZIONI:-} --network container:ga-authentik-db --shm-size 512m --env-file "$CARTELLA/authentik.env" \
        --volume "$CARTELLA/cert.pem:/prove/cert.pem:ro" --volume "$CARTELLA/key.pem:/prove/key.pem:ro" \
        --volume "$QUI/gestionale.yaml:/blueprints/custom/gestionale.yaml:ro" "$AUTHENTIK" allinone > /dev/null
    "$C" run --detach --name ga-authentik-ricevitore ${OPZIONI:-} --network container:ga-authentik-db --volume "$QUI/ricevitore.py:/ricevitore.py:ro" \
        --entrypoint python "$AUTHENTIK" /ricevitore.py > /dev/null
else
    "$C" start ga-authentik ga-authentik-ricevitore > /dev/null
fi

# Pronto solo quando c'è anche l'applicazione, col certificato di prova: il blueprint si applica per ultimo
echo "Aspetto Authentik…"
for _ in $(seq 1 "${ATTESA:-120}"); do
    if curl -fsS --max-time 20 --cacert "$CARTELLA/cert.pem" -o /dev/null https://localhost:9443/application/o/gestionale/.well-known/openid-configuration 2> /dev/null; then
        echo "Authentik pronto: source $CARTELLA/prove.env"
        exit 0
    fi
    sleep 5
done
echo "Authentik non è partito" >&2
"$C" logs --tail 60 ga-authentik >&2
exit 1
