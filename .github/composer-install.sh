#!/usr/bin/env bash
# Installa le dipendenze PHP nella CI. GitHub a volte rifiuta un download
# (HTTP 429): si riprova dopo una pausa, con i pacchetti già scaricati in cache.
set -euo pipefail

for pausa in 30 90 180 0; do
    composer install --no-interaction --prefer-dist --no-progress && exit 0
    [ "$pausa" -gt 0 ] || break
    echo "::notice::Dipendenze non scaricate, riprovo fra ${pausa} secondi"
    sleep "$pausa"
done
exit 1
