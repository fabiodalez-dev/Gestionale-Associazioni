# Log di sicurezza per Fail2ban e CrowdSec

Il gestionale limita già i tentativi di accesso. Su un server proprio si può anche bloccare l'indirizzo di chi insiste, con Fail2ban o CrowdSec.

## Accenderlo

1. Se davanti al gestionale c'è un reverse proxy, imposta prima `TRUSTED_PROXIES` ([come fare](INSTALLER.md#dietro-un-reverse-proxy)). Senza, ogni riga riporta l'IP del proxy e un blocco fermerebbe tutti.
2. Nel file `.env` scrivi `SECURITY_LOG_ENABLED=true`. Se la configurazione è in cache, esegui `php artisan config:clear`.
3. Le righe finiscono in `storage/logs/sicurezza.log`. Con `SECURITY_LOG_CHANNEL=syslog` vanno invece nel registro del server, che mette davanti a ogni riga la sua data e il nome del programma: il filtro qui sotto vale per il file.

## Formato

```
[2026-12-29T09:15:30+00:00] sicurezza.WARNING: evento=login_fallito guard=web ip=203.0.113.45
```

| Evento | Quando |
|---|---|
| `login_fallito` | password sbagliata, o accesso esterno negato, nel pannello (`web`), nell'area soci (`socio`) e nel sito (`account`) |
| `lockout` | troppi tentativi, area soci e sito |
| `two_factor_fallita` | codice sbagliato all'accesso |
| `conferma_identita_fallita` | password o codice sbagliati prima di un'azione delicata, da chi è già entrato |
| `api_auth_fallita` | chiave o token rifiutati. In più c'è `motivo=`: `auth_invalid`, `key_disabled`, `key_expired`, `association_disabled`, oppure `health_invalid` per `/health/json` |
| `honeypot` | modulo pubblico compilato da un programma |

Email, chiavi, password e browser non vengono mai scritti.

## Fail2ban

`/etc/fail2ban/filter.d/gestionale.conf`

```ini
[Definition]
failregex = ^\[\]\s*sicurezza\.WARNING: evento=(?:login_fallito|lockout|two_factor_fallita|honeypot) guard=\S+ ip=<HOST>\s*$
            ^\[\]\s*sicurezza\.WARNING: evento=api_auth_fallita guard=api motivo=(?:auth_invalid|health_invalid) ip=<HOST>\s*$
```

`/etc/fail2ban/jail.d/gestionale.conf`

```ini
[gestionale]
enabled  = true
port     = http,https
filter   = gestionale
logpath  = /percorso/del/gestionale/storage/logs/sicurezza.log
findtime = 10m
maxretry = 10
bantime  = 1h
```

- `maxretry` va tenuto alto: i soci in sede possono avere tutti lo stesso IP.
- `key_expired` e `key_disabled` restano fuori dal filtro: di solito sono integrazioni vere con la chiave scaduta. Anche `conferma_identita_fallita` resta fuori: è qualcuno che è già entrato.
- Il file deve esistere prima di avviare Fail2ban: `touch storage/logs/sicurezza.log`, con lo stesso proprietario degli altri log.
- Prova il filtro con `fail2ban-regex storage/logs/sicurezza.log /etc/fail2ban/filter.d/gestionale.conf`.

### Dietro Cloudflare

Con il proxy o il tunnel di Cloudflare le connessioni arrivano da Cloudflare, non dal visitatore: un blocco sul firewall del server non ferma nessuno. Il blocco va fatto su Cloudflare, attraverso la sua API. Dalla versione 1.0.1 Fail2ban ha già l'azione `cloudflare-token` (Ubuntu 22.04 ha la 0.11, dove manca), da indicare nella jail con un token che possa modificare solo le regole del firewall di quel dominio:

```ini
action = cloudflare-token[cftoken="TOKEN", cfzone="ID-DELLA-ZONA"]
```

Il file con il token deve poterlo leggere solo root.

## CrowdSec

Non c'è un parser pronto da installare: va scritto nella propria configurazione, sullo stesso file. Ogni riga ha sempre la forma `evento=… guard=… [motivo=…] ip=…`, con l'indirizzo alla fine, quindi basta un'espressione come questa:

```
^\[%{TIMESTAMP_ISO8601:data}\] sicurezza\.WARNING: evento=%{WORD:evento} guard=%{NOTSPACE:guard}( motivo=%{WORD:motivo})? ip=%{IP:ip}
```

Conviene contare gli stessi eventi del filtro di Fail2ban.

## Conservazione

La pulizia giornaliera (`log:pulisci`) rinomina il file in `sicurezza.log.1` dopo 7 giorni e lo cancella dopo altri 7. Con il syslog la durata la decide il server.
