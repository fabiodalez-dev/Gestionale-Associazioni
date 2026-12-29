# Azioni esterne

Un'azione esterna è un pulsante del gestionale che chiama un tuo programma. Può stare nel menu, nella scheda del socio, nell'elenco dei soci, su ogni evento, sulle domande di iscrizione in attesa o nella scheda di un progetto. Nel gestionale non gira codice tuo: il pulsante manda una richiesta firmata, il programma fa il suo lavoro e legge i dati con le [API](specs/api-area-soci.md).

## Preparazione

1. In **API REST → Azioni esterne** crea l'azione: nome, icona, dove compare, indirizzo `https`. Copia il segreto: si vede una volta sola.
2. In **API REST → Chiavi API** crea una chiave per il programma, con «Azioni esterne, scrittura» (`azioni-esterne:write`) per verificare il gettone e gli altri permessi che servono (per esempio `soci:read`).
3. Aggiungi il programma al registro dei trattamenti, se riceve dati dei soci.

Gestisce le azioni chi ha il permesso di modifica del modulo «Chiavi API, webhook e azioni esterne» e vede tutte le sedi. Le usa chi può modificare i soci, solo per i soci che vede; su un evento, una domanda o un progetto chi può modificare quello. La sola lettura non basta, perché il programma può cambiare dati.

## La richiesta

`POST` in JSON all'indirizzo dell'azione, con queste intestazioni:

| Intestazione | Contenuto |
|---|---|
| `X-Webhook-Id` | identificativo della chiamata, uguale a `chiamata_id` |
| `X-Webhook-Evento` | `azione.avviata` |
| `X-Webhook-Firma` | `t=<secondi>,v1=<firma>` |

```json
{
  "evento": "azione.avviata",
  "chiamata_id": "0199…",
  "creato_il": "2026-12-27T09:30:00+00:00",
  "associazione_id": "0198…",
  "azione": { "id": "0199…", "nome": "Stampa buste" },
  "operatore": { "id": "0198…", "nome": "Anna Bianchi", "sedi": null },
  "origine": "elenco",
  "soci": ["0198…", "0198…"],
  "risorsa": null,
  "gettone": "…64 caratteri…",
  "gettone_scade_il": "2026-12-27T09:40:00+00:00"
}
```

- `origine`: `menu`, `scheda`, `elenco`, `evento`, `iscrizione` o `progetto`. Dalla scheda `soci` ne contiene uno; dall'elenco fino a 500; da una domanda di iscrizione quello del candidato; altrimenti è vuoto.
- `risorsa`: da un evento, una domanda o un progetto dice quale, per esempio `{ "tipo": "progetto", "id": "0199…", "nome": "Doposcuola 2027" }`; altrimenti è `null`. Per una domanda non c'è il nome: i dati si leggono con `GET /api/v1/iscrizioni/{id}`. Un evento si legge con `GET /api/v1/eventi/{id}`.
- `soci`: solo gli identificativi. I dati si leggono con `GET /api/v1/soci/{id}`.
- `operatore.sedi`: `null` se l'operatore vede tutte le sedi, altrimenti gli identificativi delle sue. **La chiave API vede tutta l'associazione**: se il programma mostra dati all'operatore, rispetta questo limite.

## Verificare la firma

È la stessa dei webhook. La firma è l'HMAC-SHA256, in esadecimale, di `t`, un punto e il corpo così come arriva, calcolato con il segreto. Rifiuta le firme sbagliate o più vecchie di 5 minuti.

```php
$corpo = file_get_contents('php://input');
$firma = $_SERVER['HTTP_X_WEBHOOK_FIRMA'] ?? '';

if (! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $firma, $m)
    || abs(time() - (int) $m[1]) > 300
    || ! hash_equals(hash_hmac('sha256', $m[1].'.'.$corpo, $segreto), $m[2])) {
    http_response_code(401);
    exit;
}
```

## Verificare il gettone

Il gettone vale **una volta sola**, per 10 minuti, per quell'azione e quell'associazione. Verificalo prima di fare il lavoro: così una richiesta copiata o ripetuta non lo fa partire due volte. Si può fare anche prima di rispondere.

```bash
curl -X POST https://gestionale.example.org/api/v1/azioni-esterne/verifica \
  -H "Authorization: Bearer LA_TUA_API_KEY" -H "Content-Type: application/json" \
  -d '{"gettone": "…", "azione_id": "0199…"}'
```

Serve una chiave dell'associazione con il permesso `azioni-esterne:write`. Se il gettone è buono la risposta è `200`:

```json
{ "success": true, "chiamata_id": "0199…", "azione_id": "0199…", "associazione_id": "0198…", "operatore_id": "0198…", "origine": "elenco", "numero_soci": 2 }
```

Altrimenti:

| HTTP | `code` | Significato |
|---|---|---|
| 400 | `missing_gettone` | manca `gettone` o `azione_id` |
| 403 | `gettone_non_valido` | sconosciuto, di un'altra azione o associazione, oppure azione spenta |
| 403 | `gettone_usato` | già verificato |
| 403 | `gettone_scaduto` | troppo tardi, oppure la chiamata non è riuscita |

## La risposta

Rispondi entro 10 secondi con un codice 2xx. Se il lavoro è lungo, rispondi subito e continua dopo. Il corpo è facoltativo; se è un JSON possono esserci:

```json
{ "messaggio": "2 buste in coda", "apri": "https://buste.example.com/lavori/7" }
```

- `messaggio`: testo semplice, fino a 500 caratteri, mostrato all'operatore.
- `apri`: indirizzo `https`, fino a 2000 caratteri. L'operatore vede un collegamento e decide se aprirlo: il gestionale non porta nessuno fuori da solo. Chi apre il collegamento non è riconosciuto: se la pagina mostra dati, usa un indirizzo difficile da indovinare che scade presto, o chiedi un accesso.

Il gestionale non segue i reindirizzamenti e non riprova. Se non rispondi in tempo o rispondi con un errore, l'operatore vede che la richiesta non è riuscita e il gettone smette di valere. Se lo avevi già verificato, l'operatore legge di controllare da te prima di ripetere.

## Registro

Nella pagina delle azioni restano per 90 giorni data, operatore, azione, da dove è partita, numero dei soci ed esito. Non restano quali soci, il messaggio e l'indirizzo della risposta.
