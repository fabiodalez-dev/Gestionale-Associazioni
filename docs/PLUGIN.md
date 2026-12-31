# Plugin

Un plugin aggiunge funzioni al gestionale senza cambiarne i file. Sta in una cartella sua, `plugins/<nome>/`: gli aggiornamenti non la toccano e i suoi dati stanno in tabelle sue.

Se ti basta chiamare un tuo programma con un pulsante, sono più semplici le [azioni esterne](AZIONI-ESTERNE.md): lì nel gestionale non gira codice tuo.

## Installare un plugin

1. Fai un backup da **Amministrazione → Backup**.
2. Copia la cartella del plugin in `plugins/` sul server, con FTP o come fai di solito.
3. Il super admin apre **Amministrazione → Plugin** e preme «Accendi».

Prima di accenderlo il gestionale lo prova in un processo separato. Se non funziona resta spento e la pagina dice perché. Poi crea le tabelle e i permessi. Nella stessa pagina si sceglie quali cariche lo possono usare: gli amministratori possono sempre tutto.

**Un plugin è codice come il resto del gestionale.** Può leggere e modificare tutti i dati, di tutte le associazioni dell'installazione. Usa solo plugin di chi conosci e, se trattano dati personali, aggiungili al registro dei trattamenti.

Per aggiornarne uno, spegnilo, sostituisci la cartella e riaccendilo. Così il gestionale non lo prova mentre la copia è a metà.

Spegnerlo non cancella niente: riaccendendolo si ritrovano dati e permessi. Per toglierlo del tutto spegnilo, poi cancella la cartella; le sue tabelle, che iniziano con `plugin_`, si eliminano a mano dal database.

### Solo in alcune associazioni

Se l'installazione ha più associazioni, nella stessa pagina si sceglie dove vale il plugin: in tutte, oppure solo in alcune. «Solo alcune» si compone di tag, di associazioni spuntate una per una, o di entrambi. I tag si creano da **Associazioni → Tag**: chi entra in un tag riceve i suoi plugin, chi ne esce li perde. Se elimini l'ultimo tag scelto il plugin non vale più per nessuno.

Dove non vale, il plugin non si vede e le sue pagine non si aprono, nemmeno per il super admin mentre lavora in quell'associazione. I dati già scritti restano. Le cariche che lo possono usare sono le stesse in tutte le associazioni in cui vale, e se si rompe si spegne ovunque.

**La scelta decide chi usa il plugin, non che cosa può leggere.** Il suo codice gira comunque per tutta l'installazione.

Da terminale: `php artisan plugin:elenco`, `plugin:accendi <nome>`, `plugin:spegni <nome>`, `plugin:verifica`.

### Se qualcosa va storto

- **Dopo un aggiornamento**, del gestionale o del plugin, i plugin accesi si riprovano prima di ripartire. Con l'aggiornamento dalla pagina succede subito; copiando i file a mano ci pensa il cron entro dieci minuti. Chi non passa la prova resta spento, con il motivo nella pagina. L'aggiornamento va avanti lo stesso.
- **Un errore del plugin** all'avvio, o in una pagina del gestionale, lo spegne: dalla richiesta dopo tutto funziona senza di lui. Un errore in una pagina sua ferma solo quella pagina.
- **Se il pannello non si apre**, scrivi `PLUGIN_ATTIVI=false` nel file `.env`: li spegne tutti. Se la configurazione è in cache serve anche `php artisan config:clear`, o cancellare `bootstrap/cache/config.php`.
- La prova usa PHP da riga di comando. Se il server non lo trova, imposta `UPDATE_PHP_BINARY` nel file `.env`, come per gli aggiornamenti.

I controlli di salute segnalano i plugin fermati.

## Scrivere un plugin

Parti dall'esempio, [`docs/esempi/plugin/registro-visite`](esempi/plugin/registro-visite): usa tutto ciò che è descritto qui ed è provato a ogni modifica del gestionale.

```text
plugins/registro-visite/
├── plugin.json
├── src/PluginProvider.php        obbligatorio
├── src/…                         altre classi
├── routes/pannello.php           pagine
├── resources/views/              viste
├── database/migrations/          tabelle
└── public/                       stili, script, immagini
```

### plugin.json

```json
{
    "nome": "registro-visite",
    "titolo": "Registro delle visite",
    "descrizione": "Segna quando un socio passa in sede.",
    "autore": "Circolo Esempio",
    "versione": "1.0.0",
    "gestionale_da": "0.24.0",
    "gestionale_fino": "0.24",
    "permessi": {
        "apri": { "titolo": "Vedere e segnare le visite", "ruoli": ["segretario"] }
    }
}
```

| Campo | Contenuto |
|---|---|
| `nome` | come la cartella: lettere minuscole, numeri e trattini, fino a 40 caratteri |
| `versione` | cambiala a ogni modifica: è così che il gestionale si accorge di doverlo riprovare |
| `gestionale_da`, `gestionale_fino` | le versioni del gestionale con cui l'hai provato, comprese. `0.24` vale per tutte le 0.24.x |
| `permessi` | facoltativo. Ogni permesso si chiama `plugin.<nome>.<azione>`; `ruoli` sono le cariche che lo ricevono la prima volta, poi decide il super admin |

Non scrivere un `gestionale_fino` più alto di quello che hai provato: a parte la [parte stabile](#la-parte-stabile), le classi del gestionale possono cambiare a ogni versione. L'esempio dichiara `0.99` solo perché si prova insieme al gestionale prima di ogni versione: quando lo copi, metti la versione che usi tu.

### Classi

Le classi in `src/` hanno lo spazio dei nomi `Plugin\<Nome>\`, per esempio `Plugin\RegistroVisite\`, una per file e con lo stesso nome del file. `PluginProvider` è un normale service provider di Laravel.

Le librerie di Composer non si caricano da sole: usa quelle che il gestionale ha già.

### Pagine

`routes/pannello.php` si carica da solo. Gli indirizzi iniziano con `/plugin/<nome>`, i nomi con `plugin.<nome>.`, e servono già l'accesso e un'associazione aperta. **Ogni pagina deve avere un `can:`** con il permesso che serve, anche quelle che registri altrove: senza, il plugin non si accende. Pagine pubbliche per ora non se ne possono fare.

```php
Route::get('/', [VisiteController::class, 'index'])->middleware('can:plugin.registro-visite.apri')->name('index');
```

Le viste si chiamano `registro-visite::visite` ed estendono `layouts.app`, con le sezioni `title` e `content`. Gli script scritti nella pagina hanno bisogno di `@cspNonce`; è meglio un file in `public/`:

```blade
<link rel="stylesheet" href="{{ route('plugin.risorsa', ['nome' => 'registro-visite', 'percorso' => 'visite.css']) }}">
```

Da `public/` si leggono file `css`, `js`, `png`, `jpg`, `webp`, `gif` e `woff2`. Tutto il resto del plugin non è raggiungibile dal browser.

### Dati

- Le tabelle si chiamano `plugin_<nome>_…`. Le migration si eseguono all'accensione e dopo ogni aggiornamento del plugin. Il gestionale non torna mai indietro con le migration dei plugin.
- Ogni tabella ha `associazione_id` e ogni modello usa `App\Models\Concerns\BelongsToAssociazione`. **Senza, un'associazione vedrebbe i dati delle altre.**
- Collega `associazione_id` e `socio_id` con `cascadeOnDelete()`, così eliminando un'associazione o un socio spariscono anche i dati del plugin. Con la sola chiave esterna del socio, `whereHas('socio')` lascia fuori le persone delle sedi che chi guarda non può vedere.
- Quando si uniscono due schede doppie, le righe del plugin collegate al socio passano alla scheda che resta. Se un vincolo unico lo impedisce, la riga resta sulla scheda nel cestino e chi unisce lo legge negli avvisi.
- I backup contengono anche i plugin e le loro tabelle. L'esportazione completa di un'associazione comprende le tabelle con `associazione_id`; per importarla altrove servono gli stessi plugin accesi anche lì, altrimenti l'importazione si ferma e lo dice. L'archivio dei dati personali di un singolo socio invece non le comprende: se il plugin tiene dati personali, prevedi un modo per esportarli.

### La parte stabile

Le classi in `App\Plugin` sono fatte per i plugin. Restano compatibili; un cambiamento che le rompe viene annunciato nel [CHANGELOG](../CHANGELOG.md).

Dal metodo `boot()` del `PluginProvider`:

```php
public function boot(Agganci $agganci): void
{
    $agganci->voceMenu('Visite', 'plugin.registro-visite.index', 'plugin.registro-visite.apri', 'bi-door-open');
}
```

| Metodo di `Agganci` | Dove compare | Che pagina serve |
|---|---|---|
| `voceMenu(titolo, rotta, permesso, icona)` | menu laterale, gruppo «Plugin» | `GET` senza parametri |
| `azioneSocio(titolo, rotta, permesso, icona)` | scheda del socio | `GET` con `{socio}` |
| `azioneElencoSoci(titolo, rotta, permesso, icona)` | elenco dei soci, su quelli scelti | `POST` |
| `azioneEvento(titolo, rotta, permesso, icona)` | elenco degli eventi, fra le azioni di ognuno | `GET` con `{evento}` |
| `sezioneImpostazioni(titolo, rotta, permesso)` | Configurazioni, «Altre configurazioni» | `GET` senza parametri |

Le configurazioni le aprono solo gli amministratori dell'associazione: se il permesso di `sezioneImpostazioni` va anche ad altri ruoli, metti un collegamento anche in una pagina del plugin.

L'icona è una di [Bootstrap Icons](https://icons.getbootstrap.com). `azioneEvento` c'è dalla 0.19.0: se lo usi, metti `"gestionale_da": "0.19.0"`. Il pulsante lo vedono gli operatori, non chi guarda la pagina pubblica dell'evento.

Le voci compaiono solo a chi ha il permesso, ma la pagina deve controllarlo da sé, con `can:`.

Le pagine di un plugin, ovunque le registri, le sue voci e i permessi `plugin.<nome>.…` tengono già conto delle [associazioni scelte](#solo-in-alcune-associazioni). Ciò che gira da solo no: comandi pianificati, eventi e lavori in coda devono chiederlo a `DoveAttivo`.

| Metodo di `DoveAttivo` | Che cosa dà |
|---|---|
| `associazioni(plugin)` | le associazioni attive in cui il plugin vale |
| `in(plugin, associazione_id)` | se vale in quella |

```php
foreach (app(DoveAttivo::class)->associazioni('registro-visite') as $associazione) {
    Visita::query()->forAssociazione($associazione->id)->where(…)->delete();
}
```

In un comando nessuno ha aperto un'associazione, quindi i modelli leggono le righe di tutte: scrivi sempre di quale, con `forAssociazione()`. `DoveAttivo` c'è dalla 0.18.0: se lo usi, metti `"gestionale_da": "0.18.0"`.

`SociScelti::daRichiesta($request)` dà gli identificativi dei soci scelti nell'elenco, fino a 500, dopo aver controllato che chi preme li possa vedere tutti. Se anche uno solo non va bene si ferma con un messaggio.
