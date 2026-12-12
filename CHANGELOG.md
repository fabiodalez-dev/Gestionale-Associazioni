# Changelog

Le modifiche rilevanti di ogni versione. Le versioni precedenti alla 0.3.2 sono descritte nelle [release su GitHub](https://github.com/fabiodalez-dev/Gestionale-Associazioni/releases). Il dettaglio operativo per chi aggiorna è in [docs/AGGIORNAMENTI.md](docs/AGGIORNAMENTI.md).

## [Non rilasciato]

Modalità ASD/SSD (issue #83) per associazioni e società sportive dilettantistiche, spenta di default: certificati medici, stagione sportiva, tesseramento sportivo, corsi, abbonamenti, carnet e centri estivi, istruttori e compensi, firma e certificato nei moduli pubblici, ricevute con dati fiscali, natura istituzionale o commerciale in prima nota e riquadri della dashboard. Contiene ventidue migration; nessuna nuova variabile di configurazione.

### Da sapere prima di aggiornare

- **Migration.** `documenti_socio` riceve le colonne `sottotipo` e `data_rilascio` e un indice su associazione, tipo e scadenza; i documenti esistenti non cambiano.
- **Migration della fase 2.** `soci` riceve la colonna `qualifica` (`socio` per tutti i soci esistenti) e nascono le tabelle `affiliazioni_sportive` e `tesseramenti_sportivi`, vuote.
- **Soci "solo tesserati" esclusi dai diritti associativi.** Un socio con qualifica "Solo tesserato (atleta)" non entra nel libro soci, negli aventi diritto delle assemblee, negli elettori e nei candidati delle elezioni, nella soglia delle proposte e non può presentarle o sottoscriverle. La qualifica si sceglie solo con la modalità ASD attiva, quindi chi non la usa non vede differenze.
- **Nulla cambia finché la modalità resta spenta**, ed è spenta per tutte le associazioni: niente menu nuovo, niente controlli al check-in, promemoria dei documenti come prima.
- **Promemoria dei certificati.** Con la modalità attiva i certificati medici escono dal riepilogo giornaliero dei documenti in scadenza (`documenti:promemoria-scadenze`, alle 7:45) e hanno promemoria propri; gli altri documenti restano come prima. Un certificato già scaduto da più di una settimana oltre l'ultimo promemoria configurato non genera email all'attivazione.
- **Anno sociale invariato per chi non usa la stagione.** Le associazioni ad anno solare o con scadenza annuale, con o senza modalità ASD, continuano a usare l'anno di calendario ovunque (tessere, quote, rinnovi, apertura anno, campagna rinnovi, KPI). Il tesseramento a stagione si sceglie solo con la modalità ASD attiva e, se la modalità si spegne, le nuove tessere tornano a scadere il 31 dicembre.
- **`rinnovi:apri-anno` senza anno.** Senza argomento apre il prossimo anno sociale di ogni associazione: per quelle a stagione è la prossima stagione (es. 2027 = 2027/28). Con l'anno esplicito il comando fa quello che faceva.
- **Migration della fase 3.** `quote` riceve le colonne `categoria` (`associativa` per tutte le quote esistenti), `riferimento_type` e `riferimento_id`; `eventi` riceve `corso_id`; nascono le tabelle `corsi`, `piani_abbonamento`, `iscrizioni_corso`, `carnet` e `carnet_movimenti`, vuote.
- **Solo la quota associativa vale come quota sociale.** Tessera al pagamento, attivazione automatica del socio in attesa, "in regola" per le assemblee, rinnovi, apertura anno, campagna rinnovi, solleciti, promemoria `scadenza_quota`, controllo delle quote doppie, quota all'ammissione e storico del tesseramento guardano solo le quote di categoria `associativa`. Tutte le quote esistenti lo sono, quindi chi non usa i corsi non vede differenze.
- **Nuovo modulo di permessi "Corsi, abbonamenti e carnet".** `app:aggiorna-permessi` (lanciato dall'updater) lo porta ad admin e Presidente, completo a Operatore, Segretario e Responsabile di sede, in sola lettura a Tesoriere e Consigliere. I ruoli personalizzati vanno ricontrollati dalla pagina Ruoli e permessi.
- **Nuovo comando nello scheduler.** `carnet:aggiorna-stati` (ogni giorno alle 6:30) segna come scaduti i carnet con la data di scadenza passata.
- **Migration della fase 4.** `eventi` riceve `istruttore_id`; nascono le tabelle `istruttori`, `corso_istruttore`, `ore_istruttori` e `compensi_istruttori`, vuote.
- **Nuovo modulo di permessi "Istruttori e compensi".** `app:aggiorna-permessi` lo porta ad admin e Presidente, completo al Tesoriere, senza eliminazione al Vicepresidente, in sola lettura al Segretario. Operatore, Responsabile di sede, Consigliere e Volontario non lo ricevono: sono dati economici delle persone. I ruoli personalizzati vanno ricontrollati dalla pagina Ruoli e permessi.
- **Soglie dei compensi vuote.** Il gestionale non contiene importi di legge: le soglie annuali con cui confrontare i compensi si inseriscono in Configurazioni → Modalità ASD/SSD, da far verificare al consulente.
- **Migration della fase 5.** `documenti_socio` riceve `verificato_at` e `verificato_da`: i documenti esistenti risultano verificati alla data in cui sono stati caricati, quindi il controllo del certificato al check-in non cambia. `iscrizioni_da_confermare` riceve `allegati` (cifrato come `dati_form`) e nasce la tabella `firme_modulo`, vuota.
- **Moduli pubblici invariati finché non si sceglie altro.** Firma e certificato nei moduli di pre-iscrizione e di iscrizione dal sito sono "Non richiesta" di default e compaiono solo con la modalità ASD attiva: chi non li attiva vede gli stessi campi e la richiesta salva gli stessi dati di prima.
- **Certificati medici dai moduli pubblici "da verificare".** Un certificato caricato da chi si iscrive non vale per il controllo al check-in finché la segreteria non lo segna come verificato; con il controllo in "Rifiuta il check-in" chi ha solo quello non entra.
- **Certificati senza scadenza.** Per la modalità ASD conta solo un certificato con la data di scadenza: quelli caricati in passato senza scadenza risultano "mancanti" finché non se ne carica uno nuovo.
- **Migration della fase 6.** `categorie_movimento` e `corsi` ricevono `natura` (`istituzionale` per le righe esistenti); `movimenti`, `piani_abbonamento` e `quote` ricevono `natura` vuota (le quote anche `aliquota_iva`); `ricevute` riceve natura, aliquota, imponibile, imposta, nota fiscale, piede e dati di chi ha pagato, tutti vuoti; `soci` riceve `tutore_codice_fiscale`.
- **Ricevute già emesse invariate.** Le ricevute esistenti e quelle emesse con la modalità spenta si stampano come prima, compreso il piede "Documento non valido ai fini fiscali…". Con la modalità attiva il piede diventa modificabile e parte dalla stessa frase; la numerazione resta per anno come oggi.
- **Testi fiscali vuoti.** Nota per la detrazione delle spese sportive e nota per le attività commerciali partono vuote e spente: il gestionale non contiene testi di legge e non decide cosa sia detraibile o commerciale. La sezione delle configurazioni lo segnala come da far verificare al consulente.

### Novità

#### Modalità ASD/SSD

- **Interruttore.** Nuova sezione Configurazioni → Modalità ASD/SSD (solo chi gestisce le impostazioni): attivazione, tipo di ente (ASD o SSD), promemoria e controllo dei certificati. Accesa, compare il gruppo **Sport** nel menu e l'API `/api/v1/health` riporta il flag `asd`; spenta, le sue pagine rispondono 404.
- **Certificati medici.** Il documento "Certificato medico" del socio ha tipo (non agonistico, agonistico, esenzione sotto i 6 anni), data di rilascio e scadenza, obbligatori con la modalità attiva. Vale il certificato con la scadenza più lontana; sotto l'età di esenzione configurata (6 anni di default, calcolata dalla data di nascita) il socio risulta esente. La scheda del socio mostra lo stato del certificato a chi vede i documenti, e solo chi vede i documenti può scaricare il file del certificato e vederne tipo e data di rilascio (dati sanitari), anche con un ruolo personalizzato che vede i soci. Per gli altri documenti la data di rilascio non si confronta con la scadenza.
- **Elenco dei certificati.** Nuova pagina Sport → Certificati medici con lo stato di ogni socio attivo (scaduto, mancante, in scadenza, valido, esente), filtri, ricerca ed export CSV; in dashboard un riquadro con i conteggi e i certificati da sistemare.
- **Promemoria.** Email al socio prima della scadenza (default 30 e 7 giorni) e dopo (default 1 giorno), anche al tutore per i minorenni, senza scrivere a chi ha chiesto di non ricevere email; una sola email per giro anche se si sono saltati dei giorni, e niente promemoria a chi ha un'esenzione ancora valida. Gli amministratori ricevono un riepilogo nei giorni in cui un certificato arriva a uno dei promemoria; chi non ha ricevuto l'email (rinuncia alle email, nessun indirizzo, invio fallito) è segnato "nessuna email". I giorni dei promemoria vanno da 1 a 365.
- **Controllo al check-in.** Con "Rifiuta il check-in" scanner, kiosk degli eventi, presenze in sede e API v1 non registrano chi ha il certificato scaduto o mancante (codice `certificato_non_valido`); con "Mostra un avviso" il check-in passa e l'esito diventa giallo con il motivo. Motivo e avvisi sono dati sanitari: l'addetto al check-in, il volontario e le chiavi API senza `soci:read` ricevono il rifiuto generico `checkin_non_consentito` e nessun avviso; con un token personale conta anche il ruolo del suo proprietario. Nel check-in da file gli ingressi registrati con un avviso sono elencati nel riepilogo.

#### Stagione sportiva

- **Tesseramento a stagione.** Con la modalità ASD attiva, Configurazioni → Tesseramento offre il tipo scadenza "Stagione sportiva"; il mese di inizio (settembre di default) si sceglie nella sezione Modalità ASD/SSD. L'anno di una stagione è quello in cui comincia: tessere e quote emesse da settembre 2026 ad agosto 2027 sono della stagione 2026/27, scadono il 31/08/2027 e hanno numero `2026NNNN`.
- **Ovunque l'anno sociale.** Emissione automatica e manuale delle tessere, quota di iscrizione e di rinnovo, conferma del pagamento, attivazione al pagamento online, rinnovo dall'area soci, apertura anno, campagna rinnovi, stampa massiva, export, KPI di quote, soci e dashboard usano la stagione in corso al posto dell'anno di calendario, e le pagine la mostrano come "2026/27" (anche il segnaposto `{ANNO_VALIDITA}` di tessere ed email di rinnovo).
- **Passaggio a metà anno.** Dopo il passaggio alla stagione (o un cambio del mese di inizio) le configurazioni avvisano se ci sono tessere della stagione in corso che scadono prima della sua fine, con il pulsante "Prolunga le tessere a fine stagione" (annullate e a scadenza annuale escluse); a modalità ASD spenta il prolungamento non risponde.

#### Tesseramento sportivo

- **Qualifica del socio.** Nella scheda del socio (con la modalità attiva): "Socio", "Solo tesserato (atleta)" o "Socio e tesserato", con un filtro nell'elenco soci.
- **Affiliazioni.** Nuovo riquadro in Configurazioni → Modalità ASD/SSD con le affiliazioni dell'associazione (FSN, DSA, EPS o altro, con sigla e codice di affiliazione); eliminandone una, i tesseramenti già registrati tengono il nome dell'ente.
- **Tesseramenti sportivi.** Nuovo tab Sport nella scheda del socio per registrare tessera dell'ente, disciplina, qualifica sportiva (atleta, tecnico, dirigente, giudice), agonista e date per stagione; nuova pagina Sport → Tesseramenti sportivi con filtro per stagione, ricerca ed export CSV. Stessi permessi delle tessere; unione dei soci duplicati ed export dei dati personali li comprendono.

#### Corsi, abbonamenti e carnet

- **Corsi e centri estivi.** Nuova pagina Sport → Corsi: disciplina, stagione, date, sede, capienza, fasce d'età e certificato richiesto. Le lezioni si generano dalla scheda del corso come serie settimanale di eventi riservati ai soci; nell'elenco eventi restano nascoste, con l'interruttore "Mostra le lezioni dei corsi".
- **Piani di abbonamento.** Nuova pagina Sport → Piani di abbonamento: a periodo (mesi o giorni, per esempio la settimana di un centro estivo) o carnet di ingressi con validità in giorni, per un corso o per tutti.
- **Iscrizioni.** Dal tab Sport della scheda del socio, nel riquadro "Corsi e carnet": oltre la capienza l'iscrizione va in lista d'attesa e, quando si libera un posto (ritiro o iscrizione eliminata), il primo in lista passa al corso. Un'iscrizione con una quota non si elimina: si segna come ritirata, oppure si elimina prima la quota. Il periodo coperto per chi passa dalla lista d'attesa parte dal giorno in cui passa al corso (o dall'inizio del corso, se è più avanti) per i periodi chiesti all'iscrizione, e la quota è di quei periodi. L'iscrizione crea la quota del corso (categoria "Corso" o "Centro estivo", prezzo per il numero di periodi) da pagare entro 30 giorni; se il corso chiede un certificato e quello del socio non va bene, chi vede i documenti riceve un avviso.
- **Carnet.** Acquisto dalla scheda del socio con quota di categoria "Carnet"; nuova pagina Sport → Carnet con ingressi residui, scheda con lo storico, restituzione di un ingresso, rettifica e annullo. Al check-in di una lezione (scanner, kiosk degli eventi, API v1) si scala un ingresso dal carnet valido che scade prima, una sola volta per lezione anche con letture ripetute; chi ha un abbonamento a periodo che copre la lezione non scala nulla. Senza ingressi il check-in passa con un avviso oppure, se scelto nella configurazione, viene rifiutato (codice `carnet_senza_ingressi`). Facoltativo lo scalo anche alle presenze in sede: se la presenza è registrata ma lo scalo non riesce, il nuovo invio lo recupera. Un ingresso si restituisce solo se il carnet non ha già tutti gli ingressi. Nell'area soci il socio vede i suoi carnet.
- **Certificato solo alle lezioni.** Il controllo del certificato al check-in può valere ovunque (come prima) o solo alle lezioni dei corsi.
- **In prima nota** gli incassi di corsi, carnet e centri estivi finiscono nella categoria "Corsi e attività sportive", separati dalle quote associative.

#### Istruttori e compensi

- **Istruttori.** Nuova pagina Sport → Istruttori: anagrafica (anche collegata a un socio), qualifica, tipo di rapporto e compenso a ore, fisso a lezione, in percentuale sugli incassi dei corsi o nessuno. Dalla scheda si assegnano i corsi, ciascuno con tariffa e percentuale proprie se servono.
- **Istruttore delle lezioni.** Generando le lezioni di un corso si sceglie l'istruttore della serie; dalla scheda del corso si cambia per la singola lezione (sostituzioni). Senza istruttore, la lezione vale per tutti gli istruttori del corso.
- **Ore.** La scheda dell'istruttore propone le lezioni già svolte e non ancora registrate: un clic le registra come ore, con durata e tariffa del momento, una sola volta per lezione. Si possono aggiungere ore a mano, con l'importo calcolato o indicato.
- **Compensi.** Si calcola e liquida il compenso di un periodo: ore non ancora liquidate più la percentuale sulle quote pagate nel periodo dei corsi dell'istruttore (corso, centro estivo e carnet del corso). Due compensi dello stesso istruttore non possono sovrapporsi. Il pagamento registra un'uscita in prima nota nella categoria "Compensi istruttori", una sola anche con un doppio invio; annullarlo la elimina.
- **Riepilogo annuale.** Nuova pagina Sport → Compensi istruttori: per anno solare il pagato (per data di pagamento) e il da pagare di ogni istruttore, confrontati con le soglie configurate (sotto, vicina, superata), ed export CSV dei compensi dell'anno.
- **Dati personali.** Unione dei soci duplicati ed export dei dati personali comprendono la scheda istruttore collegata al socio, con ore e compensi.

#### Firma e certificato nei moduli pubblici

- **Impostazioni.** In Configurazioni → Modalità ASD/SSD, riquadro "Moduli pubblici": firma e certificato medico non richiesti, facoltativi o obbligatori, per la pre-iscrizione (anche il rinnovo dei dati dal link) e per l'iscrizione dal sito, con o senza account.
- **Certificato medico.** PDF o foto (JPG, PNG, WebP) fino a 10 MB con tipo, data di rilascio e scadenza (non già passata). Il tipo del file si controlla dal contenuto; le foto vengono ridotte e salvate senza EXIF. Diventa un documento del socio "da verificare".
- **Firma.** Riquadro in cui firmare con il dito o il mouse, con il pulsante "Cancella", il nome di chi firma e la veste (interessato o genitore/tutore). È una firma elettronica semplice: l'immagine, ricodificata dal server entro limiti di peso e dimensioni, è un documento privato del socio; restano registrati data e ora, indirizzo IP, browser e l'impronta SHA-256 della dichiarazione e dei dati firmati.
- **Iscrizione da ospite.** Firma e certificato aspettano la conferma dell'email su disco privato, cifrati nei riferimenti, e passano al socio al clic sul link; se la conferma scade, la riga e i file vengono eliminati. Un invio con l'email di un socio esistente scarta gli allegati senza dirlo, come scarta il resto. Firma e file non entrano mai nei dati del modulo salvati con la richiesta.
- **Verifica.** Nuovo stato "Da verificare" nella pagina Certificati medici (con filtro), nel riquadro della dashboard e nella scheda del socio; il pulsante "Verificato" (a chi può caricare documenti del socio) lo rende valido. Nella pagina Richieste iscrizione si vedono firma e certificato inviati, con download e verifica; il certificato solo a chi vede i documenti.
- **Dati personali.** Unione dei soci duplicati ed export dei dati personali comprendono le firme dei moduli.

#### Ricevute, fisco e dashboard

- **Impostazioni fiscali.** Nuovo riquadro "Ricevute e fisco" in Configurazioni → Modalità ASD/SSD: nota per la detrazione con segnaposto (`{intestatario}`, `{codice_fiscale}`, `{pagante}`, `{importo}`, `{anno}`), fascia d'età (5-18 anni di default, all'età compiuta alla data del pagamento), categorie di quota e metodi esclusi (contanti di default); piede delle ricevute; scorporo dell'IVA con aliquota predefinita e nota per le ricevute commerciali; natura delle categorie di prima nota. Tutto vale per le ricevute emesse da quel momento. Il riquadro compare e si salva solo a modalità attiva.
- **Ricevute.** All'emissione la ricevuta di una quota salva natura, scorporo dell'IVA (prezzi IVA compresa, imponibile arrotondato al centesimo e imposta per differenza; solo con partita IVA dell'associazione e IVA attiva, per le quote commerciali), nota fiscale, piede e chi ha pagato; il PDF li stampa dall'istantanea, quindi cambiare le impostazioni non tocca le ricevute già emesse. La fatturazione elettronica resta fuori.
- **Chi ha pagato.** Nella registrazione di un pagamento si indicano nome e codice fiscale di chi ha pagato; per un socio minorenne la finestra propone il tutore della scheda. Senza indicazione, per un minorenne vale il tutore (o chi ha firmato il modulo come genitore/tutore). Nella scheda del socio c'è il nuovo campo facoltativo "Codice fiscale del tutore", validato.
- **Natura istituzionale o commerciale.** Si sceglie su corsi (istituzionale di default), piani di abbonamento (vuoto = come il corso), categorie di prima nota e singoli movimenti (vuoto = come la categoria). Le quote dei corsi e dei carnet la ereditano, l'incasso in prima nota la riporta e il pagamento di un compenso prende quella della categoria "Compensi istruttori". Il report economico divide entrate, uscite e saldo per natura.
- **Quote per categoria.** L'elenco delle quote mostra la categoria (corso, carnet, centro estivo) accanto alla causale, con un filtro che vale anche per l'export CSV; KPI delle quote e dashboard dividono l'incassato dell'anno per categoria. L'API v1 riporta `categoria` nelle quote e accetta `filter[categoria]`.
- **Dashboard.** Nuovi riquadri "Lezioni di oggi" (orario, presenti su iscritti, link al kiosk del check-in per chi può usarlo) e "Carnet in esaurimento" (ingressi residui fino alla soglia configurata, 2 di default, o scadenza entro 14 giorni), per chi vede i corsi; come i certificati, solo con la modalità attiva e nella vista di un'associazione.

### Correzioni

- Il caricamento dalla pagina Documenti soci chiede anche il tipo di documento, come il tab Documenti della scheda socio: senza, un certificato caricato da lì non risultava tale.
- Il docblock di `documenti:promemoria-scadenze` diceva che il comando non era nello scheduler: gira ogni giorno alle 7:45.

## [0.4.0] - 2026-12-03

Versione funzionale: raccoglie una cinquantina di richieste aperte su GitHub, dalle elezioni con ballottaggio all'estratto conto del socio, dal registro delle presenze in sede alla revisione inventariale, fino a un installer più corto e a un aggiornamento che ripara da solo lo schema del database. Contiene 22 migration e nessuna nuova variabile di configurazione obbligatoria. La ricerca degli indirizzi per CAP richiede un file dei CAP che il pacchetto non include (vedi sotto).

### Da sapere prima di aggiornare

- **Migration e dati già presenti.** Le migration aggiungono tabelle e colonne e calcolano i valori per i dati esistenti: codice inventario delle attrezzature, telefono normalizzato dei soci per la ricerca, righe dell'estratto conto per tutte le quote e le prenotazioni a pagamento già presenti, intestatario delle ricevute delle prenotazioni, impronta dei template email ancora identici al predefinito. Su un archivio grande il primo `migrate` dura qualche secondo in più; il backup del database prima dell'aggiornamento resta automatico.
- **Comandi eseguiti dall'aggiornamento.** Dopo `migrate` l'updater lancia `app:allinea-schema` (crea tabelle e colonne che mancano rispetto allo schema della versione, senza mai toglierne), `app:aggiorna-permessi`, `app:sincronizza-template-email` e `soci:rielabora-foto`; un errore in `app:allinea-schema`, `app:sincronizza-template-email` o `soci:rielabora-foto` resta nel log senza fermare l'aggiornamento. Chi aggiorna a mano (copia dei file o `git pull`) li lancia dopo `migrate`, nello stesso ordine; l'allineamento dello schema parte comunque al primo caricamento di una pagina, ma solo quando non restano migration da eseguire. Dettagli in [docs/AGGIORNAMENTI.md](docs/AGGIORNAMENTI.md).
- **Foto dei soci rielaborate.** Le foto vengono raddrizzate, ritagliate in 4:5 a 480 × 600 e salvate senza metadati EXIF e GPS; `soci:rielabora-foto` fa lo stesso con quelle già caricate (salta quelle già elaborate, quindi si può rilanciare). Finché non gira, tessere ed export GDPR usano l'originale.
- **Estensione PHP `exif`.** Entra tra i requisiti dell'installer e compare in Impostazioni di sistema. Un hosting che non la ha continua a funzionare: le foto del socio vengono ritagliate ma non raddrizzate, e le immagini caricate negli altri punti restano come sono, senza riduzione.
- **Pagina dello scanner non più aperta a tutti.** Prima la vedeva qualsiasi utente del pannello; ora serve un permesso di check-in, `eventi.update` o `tessere.view`. Il Volontario, che non poteva comunque registrare ingressi, non la vede più.
- **Permessi nuovi.** `app:aggiorna-permessi` porta i permessi puntuali "Scanner, kiosk e presenze" (`checkin.view`) e "Registrare check-in e presenze" (`checkin.create`) ad admin, Presidente, Vicepresidente e Segretario, e il nuovo modulo "Presenze in sede (kiosk)": consultazione e registrazione ad admin, Operatore, Presidente, Vicepresidente, Segretario e Responsabile di sede, sola lettura al Consigliere, solo registrazione degli ingressi a Volontario e Addetto check-in. Operatore e Responsabile di sede non ricevono `checkin.*`, perché aprirebbe l'appello delle assemblee che non è nel loro ruolo: continuano a usare scanner e kiosk degli eventi con i permessi sugli eventi o sulle tessere. I ruoli personalizzati vanno ricontrollati dalla pagina Ruoli e permessi.
- **Nuovo ruolo "Addetto check-in".** Compare nella pagina Ruoli e permessi senza migration; vedi le Novità.
- **Permessi cambiati.** L'import dei soci che modifica soci già presenti richiede anche il permesso di modifica dei soci: senza, quelle righe vengono scartate con un messaggio. La ricevuta di una prenotazione si scarica dal gestionale solo con il permesso di vedere le quote, come le ricevute delle quote.
- **Template email.** I template mai personalizzati passano da soli ai nuovi testi predefiniti; quelli modificati restano come sono e la pagina dei template mostra l'anteprima del nuovo predefinito con le differenze, da applicare con "Ripristina predefinito" se lo si vuole. Un template cancellato non viene ricreato.
- **Codici delle attrezzature.** L'aggiornamento assegna un codice ATT-000001, ATT-000002… alle attrezzature già presenti, in ordine di inserimento e separatamente per ogni associazione.
- **`public/robots.txt` generato dall'applicazione.** Il `robots.txt` ora lo genera l'applicazione, con l'indirizzo della sitemap. L'aggiornamento cancella il vecchio file statico se è quello distribuito fino alla 0.3.2; se l'avevi personalizzato resta al suo posto (lo trovi segnalato nel log) e, finché c'è, viene servito al posto di quello nuovo: cancellalo a mano dopo aver ripreso le regole che ti servono.
- **Avvisi delle elezioni.** Le elezioni già proclamate risultano già comunicate e non generano email. Un'elezione con le candidature aperte al momento dell'aggiornamento manda l'avviso ai soci al primo giro del comando giornaliero, alle 8:15.
- **Cron consigliato, non più obbligatorio.** Senza cron le attività programmate partono dalle visite al sito, ma solo con PHP-FPM o LiteSpeed (vedi Installazione, aggiornamenti e manutenzione). Il super admin vede in dashboard un avviso se il cron non gira da più di un giorno, con il comando da incollare già completo del percorso dell'app.
- **Stampa massiva delle tessere in coda.** Oltre le 500 tessere la stampa passa da una coda dedicata, `stampa`, un blocco di 100 tessere alla volta. Il comando del cron e il worker vanno lanciati con `--queue=default,stampa` (il comando esatto lo mostrano la pagina finale dell'installer e l'avviso in dashboard): un worker permanente avviato con il vecchio `queue:work` non elabora la stampa finché non viene riavviato con la nuova opzione. Il cron di riserva non elabora questa coda, quindi senza un cron vero la stampa oltre le 500 tessere viene rifiutata con un avviso. Il `retry_after` predefinito della coda sale da 90 a 360 secondi perché un blocco non venga ripreso da un secondo worker mentre il primo lavora: chi lo ha fissato nel `.env` (`DB_QUEUE_RETRY_AFTER` o equivalenti) lo porti almeno a 360.
- **Conservazione dei dati.** Il nuovo `log:pulisci` gira ogni notte alle 3:45: il log delle email oltre 12 mesi diventa un conteggio mensile per esito e le righe si cancellano, gli accessi falliti oltre 90 giorni si cancellano (login e logout riusciti restano), i file temporanei di import e anteprime oltre 7 giorni si cancellano. Alla stessa ora `presenze:anonimizza` toglie il nome del socio o dell'ospite dalle presenze in sede più vecchie di 365 giorni, e subito alla cessazione o all'eliminazione del socio; lo storico delle importazioni si elimina dopo 12 mesi. L'informativa privacy predefinita riporta queste durate nella sezione Conservazione: chi usa un testo proprio le aggiunga.
- **Indirizzi per CAP.** Il dataset dei comuni incluso ha nomi, province e codici catastali ma non i CAP: la ricerca per comune funziona subito, quella per CAP dopo `php artisan app:comuni-aggiorna --cap <file>` con un CSV di codice catastale e CAP. Il file generato sta in `resources/data/comuni.json`, che ogni aggiornamento sovrascrive: il comando va rilanciato dopo ogni aggiornamento.

### Novità

#### Assemblee ed elezioni

- **Avvisi ai soci.** Quando si aprono le candidature i soci con diritto di voto ricevono un'email con periodo, posti e link all'area soci: subito se l'elezione nasce a candidature già aperte, altrimenti il primo giorno del periodo con il comando giornaliero `elezioni:avvisa-candidature` (alle 8:15, nel cron già configurato). Dopo la proclamazione ricevono il risultato con gli eletti. Ogni avviso parte una sola volta; se l'invio fallisce, lo stesso comando lo ritenta. Se l'elenco degli aventi diritto dell'assemblea è già calcolato si avvisano loro, altrimenti i soci attivi.
- **Ballottaggio.** Nuova regola di parità: se allo scrutinio l'ultimo posto è conteso da candidati a pari preferenze, l'elezione resta in attesa di ballottaggio invece di decidere per anzianità. La segreteria apre un secondo turno, online e in sala, tra i soli candidati a pari preferenze e per i posti rimasti; chi ha votato al primo turno vota di nuovo. A un'ulteriore parità, anche senza voti, prevale chi è iscritto da più tempo. Il verbale riporta il ballottaggio.
- **Liste.** Una candidatura può indicare la lista di appartenenza, dalla segreteria o dall'area soci; sulla scheda i candidati sono raggruppati per lista, e una lista scritta con maiuscole o spazi diversi riprende la grafia già usata nella stessa elezione.
- **Conflitti di interesse nelle cariche.** L'elenco delle cariche attive mostra per ogni titolare se la dichiarazione annuale è "Dichiarato" o "Mancante", con il link al registro; la colonna la vede solo chi ha accesso alle riunioni. Con una raccolta in corso, la nomina dalla pagina degli organi sociali, il cambio di titolare di una carica o la proclamazione di un'elezione chiedono subito la dichiarazione al nuovo titolare che non l'ha presentata. Se l'email non parte la nomina resta registrata e la richiesta la ritenta il promemoria mensile.
- **Appello con lettore e da file.** L'appello registra le letture della tessera senza ricaricare la pagina, con quorum e ultime letture aggiornati sul posto, cerca il socio per nome tra gli aventi diritto quando la tessera manca, e accetta il file .txt o .csv di un lettore offline (vedi Tessere, check-in e presenze).

#### Soci e anagrafica

- **Dati dal codice fiscale.** Sesso, luogo, provincia e codice catastale di nascita si ricavano dal codice fiscale (omocodie comprese) con un elenco locale di comuni, comuni soppressi e Stati esteri: il form compila solo i campi vuoti e segnala, senza bloccare, i dati incoerenti. Valgono in nuova iscrizione, modifica, modulo pubblico (nuovi campi standard, nascosti di default), import ed export.
- **Città, provincia e CAP.** Nei form di socio, nuova iscrizione, profilo dell'area soci, configurazioni, modulo pubblico e registrazione dell'associazione, scegliendo il comune si compilano provincia e CAP e scrivendo il CAP si propongono i comuni, senza sovrascrivere quello che si è scritto. Per i CAP vedi "Da sapere prima di aggiornare".
- **Ricerca globale (⌘K).** Trova il socio per telefono in qualsiasi formato (`333 12 34 567`, `+393331234567`, `3331234567`), per numero di tessera o di socio, incollando l'URL del QR della tessera e per codice fiscale anche parziale e in minuscolo. Le corrispondenze esatte compaiono prima delle parziali; i risultati restano nel perimetro di sede dell'utente.
- **Foto del socio.** Raddrizzata, ritagliata in 4:5 e senza metadati, con l'anteprima del ritaglio nella scheda e il pulsante "Scatta foto" sul telefono; anche le foto da 12 megapixel passano con un `memory_limit` di 128 MB.
- **Riferimenti a dati eliminati.** Lista soci, gruppi dinamici, ruoli e configurazione dei moduli segnalano i valori che puntano a gruppi, sedi, categorie, tipi socio o campi personalizzati eliminati; un gruppo dinamico eliminato non mostra più nessun socio invece di tutti, e un ruolo limitato a sedi che non esistono più dice "nessun accesso" invece di "Tutte le sedi". La pagina di salute conta questi riferimenti.
- **Controllo di integrità dei dati.** Nuova pagina Integrità (super admin e admin dell'associazione) che trova prenotazioni su eventi eliminati, tessere di soci eliminati, tessere e quote doppie, movimenti senza origine, eventi oltre la capienza, liste d'attesa che potrebbero avanzare e allegati senza file su disco; dove è sicuro lo fa riparare con un clic, negli altri casi spiega cosa fare. `integrita:verifica` gira ogni notte alle 4:30 e la pagina di salute avvisa se trova anomalie.
- **Discussioni tra soci.** Uno spazio può essere riservato ai soci di un gruppo dinamico, e ogni messaggio può portare fino a 3 immagini (jpg, png, webp, 2 MB ciascuna), visibili solo a chi entra nello spazio e rimosse con il messaggio.
- **Calendario personale.** Soci (dal profilo dell'area soci) e staff (dalla pagina Calendario personale, collegata al calendario eventi) ricevono un indirizzo .ics da aggiungere al calendario del telefono: per il socio eventi a cui partecipa, prenotazioni attive, turni e riunioni; per lo staff, secondo i permessi e la sede, anche quote in scadenza aggregate, scadenze, adempimenti, fine dei mandati e riunioni. L'indirizzo si rigenera o si disattiva in ogni momento e smette di funzionare a cambio password, sospensione o perdita dell'accesso.

#### Quote, estratto conto e ricevute

- **Estratto conto del socio.** Nella scheda socio e nella nuova pagina dell'area soci: addebiti e pagamenti di quote e prenotazioni a pagamento con saldo progressivo, ricevute ed export CSV. Il registro non si modifica: le correzioni sono storni, automatici quando cambia la quota o si annulla una prenotazione, o manuali con motivo obbligatorio (quota condonata, rimborso), e la sincronizzazione non annulla mai uno storno manuale. L'unione dei duplicati sposta l'estratto conto sul socio principale.
- **Ricevute delle prenotazioni.** Le prenotazioni pagate hanno una ricevuta numerata nella stessa serie delle quote, scaricabile dal gestionale, dall'area soci e dall'area account; nelle aree riservate la vede solo il socio intestatario.
- **Pagamenti doppi da verificare.** Un secondo incasso sulla stessa quota (webhook Stripe o PayPal con un'altra transazione, oppure "Registra comunque" su una quota già pagata in sede) non tocca la quota e finisce nella nuova pagina Pagamenti da verificare, con il contatore in Quote e pagamenti. Si risolve come rimborsato, credito (che resta nell'estratto conto del socio) o archiviato; il rimborso si fa fuori dal gestionale.
- **Verifica pubblica di ricevute e attestati.** Il PDF della ricevuta e l'attestato di volontariato portano un codice (XXXX-XXXX-XXXX) e un QR che rimandano a `/verifica-documento`, dove chiunque vede se il documento è valido o annullato, con il nominativo abbreviato e senza codice fiscale. Il codice resta anche quando la quota o il socio vengono eliminati, e allora risulta annullato.
- **Scadenze nei giorni aperti.** Le scadenze calcolate (finestra di pagamento dopo la promozione dalla lista d'attesa, apertura dell'anno, quote create in automatico) slittano al primo giorno aperto della sede; una data scelta a mano resta quella, con un avviso se cade in un giorno chiuso. Solleciti e promemoria di rinnovo non partono nei giorni di chiusura e recuperano al primo giorno aperto, comprese le tessere scadute durante la chiusura.

#### Tessere, check-in e presenze

- **Formati di stampa delle tessere.** Il PDF della tessera e la stampa massiva escono in A4 (il layout di sempre), in formato carta di credito CR80 o su un A4 da 10 biglietti con linee e crocini di taglio.
- **Stampa massiva oltre le 500 tessere.** Invece di essere rifiutata va in coda, un blocco di 100 tessere alla volta; alla fine chi l'ha chiesta riceve, nel gestionale e via email, il link allo ZIP dei PDF, valido 24 ore e solo per lui. Oltre le 10.000 tessere va ristretta con i filtri.
- **Ruolo Addetto check-in.** Scanner, kiosk e presenze degli eventi, appello delle assemblee e kiosk delle presenze in sede, senza accesso ad anagrafica, quote, tessere ed export: non vede le email delle prenotazioni e un rifiuto per socio non attivo o tessera non valida gli arriva con un messaggio unico, senza lo stato del socio. Si assegna dalla pagina Ruoli e permessi, si combina con altri ruoli e si limita per sede (limitato a qualche sede, non apre l'appello delle assemblee). Nel menu compare la voce "Check-in", e la pagina dello scanner elenca le assemblee vicine con il link all'appello.
- **Lettori di codici USB.** Check-in degli eventi, kiosk dell'evento e appello tengono il cursore nel campo di lettura, distinguono il lettore dalla tastiera, accodano le letture rapide senza perderne e danno un bip diverso per riuscita, doppione ed errore.
- **Ricerca del socio per nome.** Per chi ha dimenticato la tessera, check-in degli eventi, kiosk e appello propongono i soci mentre si scrive, da confermare con un pulsante.
- **Letture da file.** Check-in degli eventi e appello delle assemblee accettano il file .txt o .csv di un lettore offline (un codice per riga, al massimo 2000): i codici sono riconosciuti come fa lo scanner, un codice ripetuto conta una volta e alla fine compare il riepilogo per esito con le righe non riuscite.
- **Registro delle presenze in sede.** Nuovo kiosk all'ingresso della sede (Presenze in sede) che registra l'ingresso con la tessera, con la ricerca del socio per nome o come ospite con nome e motivo; con più sedi chiede quale, e un secondo passaggio entro 5 minuti non conta. Il riepilogo mostra ingressi del giorno, per giorno, per fascia oraria e i soci più presenti. Dopo 365 giorni le presenze restano solo come numeri, senza nomi.

#### Import ed export

- **Import dei soci in più passi.** Dopo il caricamento si sceglie a quale campo corrisponde ogni colonna, già proposta riconoscendo le intestazioni in italiano e inglese e i campi personalizzati; poi un'anteprima mostra le prime righe con gli errori e i totali, e solo la conferma scrive.
- **Import che aggiorna.** Un socio già presente (riconosciuto per codice fiscale, email o numero socio) viene aggiornato con le sole celle piene invece di essere scartato come doppione: reimportare lo stesso file non crea doppioni e non cambia nulla. Una riga che indicherebbe un'altra persona viene scartata: abbinata per email basta un nome o un cognome diverso (un indirizzo di famiglia non rinomina il socio), abbinata per numero socio, o per email con lo stesso numero socio, servono nome e cognome entrambi diversi, così si può correggere un refuso reimportando l'export.
- **File grandi.** L'import procede a blocchi di 200 righe con la barra di avanzamento e riprende da dove si era fermato se la pagina si chiude; un import fermo da più di 48 ore viene chiuso da solo. L'export CSV dei soci esce in streaming e l'XLSX senza il calcolo automatico delle colonne, e il libro soci in PDF esce a blocchi (uno ZIP di parti quando è lungo) per non esaurire la memoria con migliaia di soci.
- **Storico delle importazioni.** Ogni import resta in una pagina con chi, quando, file, conteggi (creati, aggiornati, invariati, scartati) ed errori per riga e colonna, e il CSV delle righe scartate con i motivi si corregge e si reimporta così com'è. Chi è limitato ad alcune sedi vede solo le importazioni fatte da lui.

#### Eventi e mini-sito

- **Catalogo eventi con ricerca e filtri.** Parole nel titolo, nella descrizione o nel luogo, periodo, gratuiti o a pagamento, solo con posti liberi; i risultati si aggiornano mentre si scrive e Indietro e Avanti del browser ripristinano i filtri.
- **Anteprime sui social.** Ogni evento pubblicato ha un'immagine 1200 × 630 generata nei colori del mini-sito, con titolo, data, luogo e logo, aggiornata a ogni modifica; senza GD con FreeType si usa il logo dell'associazione.
- **Motori di ricerca.** Sitemap XML della piattaforma e di ogni mini-sito, `robots.txt` generato con l'indirizzo della sitemap, dati strutturati schema.org dell'associazione e degli eventi, indirizzo canonico e breadcrumb su ogni pagina pubblica. Tutto il resto (pannello, area soci, PDF, link di pagamento) risponde `noindex`.
- **Feed RSS e llms.txt.** Ogni mini-sito pubblica `/a/{slug}/feed.xml` con i prossimi eventi e le novità, e un `llms.txt` che riassume l'associazione per i motori basati sui modelli linguistici; la piattaforma ne ha uno con l'elenco delle associazioni.
- **Bilancio sociale.** Soci ripartiti anche per sede, eventi per pubblico e costo, ore dei volontari per mansione e missione dell'associazione; nel PDF logo e colore dell'associazione e fino a 4 foto per sezione, scelte solo tra le gallerie pubbliche degli eventi aperti al pubblico.

#### Spazi, chiusure e attrezzature

- **Calendario delle chiusure.** Nuova pagina accanto a Sedi con le festività nazionali dell'anno, calcolate da sole (Pasqua compresa, e il 4 ottobre dal 2026), e le chiusure dell'associazione o di una sede, anche ricorrenti ogni anno e sospendibili. Le usano scadenze, promemoria, prenotazioni degli spazi e prestiti.
- **Prenotazioni degli spazi.** Un giorno chiuso non si prenota: il messaggio indica il motivo e la prima data aperta e libera con lo stesso orario. Nella vista settimanale i giorni chiusi sono grigi con il motivo, e "Nuova prenotazione" propone la prima fascia libera. Una prenotazione dura al massimo 90 giorni.
- **Prestiti.** La restituzione proposta cade nel primo giorno aperto della sede dello spazio; la nuova azione Proroga sposta la data (mai nel passato) al primo giorno aperto e la annota nel registro attività.
- **Codice e categoria delle attrezzature.** Ogni attrezzatura ha un codice unico nell'associazione (ATT-000001, automatico o scritto a mano), una categoria facoltativa e il nuovo stato "Perso", usabili in ricerca e filtri; un'attrezzatura persa non si presta più.
- **Etichette adesive.** Dall'inventario si stampano etichette su fogli A4 (3 × 8, 3 × 7, 2 × 7, 2 × 4) con nome, codice, codice a barre Code 128 per i lettori USB e QR che apre la nuova scheda dell'attrezzatura.
- **Revisione inventariale.** Da Inventario → Revisioni si apre una conta fisica su tutto l'inventario o su una sede, categoria, spazio o ubicazione, leggendo i codici con la fotocamera, con un lettore USB o da file. Ogni lettura è trovata, fuori posto, in prestito, sconosciuta o ripetuta, e il riepilogo torna sempre. Alla chiusura restano il report PDF e CSV, e solo l'admin dell'associazione può segnare come persi i pezzi mancanti.

#### Installazione, aggiornamenti e manutenzione

- **Installer in tre passi.** Requisiti, database e super admin: la creazione del super admin chiude l'installazione ed entra subito nel gestionale, su una pagina di benvenuto con il comando del cron e la password dei backup. Il server di posta si configura da Impostazioni di sistema → Email, e la dashboard lo ricorda finché manca.
- **Diagnosi dell'installer.** `/install/diagnosi` spiega, senza mostrare password né percorsi completi, perché un'installazione non va avanti (file di blocco, `.env`, connessione al database, schema, super admin) e cosa fare; gli errori del wizard la collegano.
- **Controllo della riscrittura degli URL.** La pagina di benvenuto e la pagina di salute provano l'indirizzo del sito e dicono se va ricaricato il `.htaccess` di `public/` o anche quello di radice.
- **Schema riparato dopo l'aggiornamento.** `app:allinea-schema` confronta il database con lo schema della versione e aggiunge tabelle e colonne mancanti (aggiornamenti interrotti, tabelle toccate a mano); l'esito, con gli indici da ricreare a mano, è nella pagina di salute.
- **Template email aggiornati.** I nuovi testi predefiniti arrivano ai template mai personalizzati, anche con il comando `app:sincronizza-template-email`.
- **OPcache svuotata.** Dopo la copia dei file e dopo un eventuale ripristino l'updater svuota la cache degli opcode, così i server con `opcache.validate_timestamps=0` non continuano a eseguire la versione vecchia fino al riavvio di PHP.
- **Cron di riserva.** Se lo scheduler non dà segni di vita da più di 5 minuti, una visita al sito al minuto recupera dopo la risposta, entro 20 secondi, le attività che sarebbero dovute partire, ciascuna una volta sola, poi la coda; resta fuori il backup. Funziona con PHP-FPM o LiteSpeed, anche dove `exec` è disabilitato; con Apache mod_php o CGI resta spento.

#### API e trasparenza

- **`GET /api/v1/health`.** Stato del database e versione del gestionale e dell'API, senza credenziali; con una chiave o un token validi aggiunge l'associazione, l'accesso in lettura e scrittura a soci, tessere, quote ed eventi (che per un token tiene conto anche dei permessi del proprietario) e gli interruttori dei moduli.
- **Trasparenza in CSV e JSON.** L'elenco dei documenti pubblici della pagina Trasparenza si scarica da `/a/{slug}/trasparenza.csv` e `/a/{slug}/trasparenza.json`, con le stesse righe della pagina.

#### Telefono e accessibilità

- **Pagine a 390 px.** Tutte le pagine del pannello, dell'area soci, dell'area account e del mini-sito sono provate alla larghezza di un telefono: niente scorrimento orizzontale, campi a 16 px che non fanno zoomare iOS, tabelle che diventano schede con le etichette delle colonne.
- **Foto dal telefono.** Accanto ai caricamenti di foto del socio, documenti, allegati e galleria eventi c'è il pulsante "Scatta" che apre la fotocamera. Le immagini caricate vengono ridotte a 2000 px sul lato lungo, raddrizzate e salvate senza metadati, GPS compreso; i PDF e gli altri file non cambiano.
- **Lettori di schermo.** Il catalogo eventi annuncia il numero dei risultati mentre si filtra.

### Sicurezza

- La pagina dello scanner richiede un permesso di check-in (prima era aperta a ogni utente del pannello); il check-in con la tessera accetta al massimo 120 richieste al minuto, per non permettere di provare numeri di tessera in serie.
- Le foto dei soci non conservano più l'originale con EXIF e GPS, nemmeno nell'export GDPR, e le immagini caricate nel resto del gestionale perdono i metadati (EXIF, XMP, IPTC). Un'immagine oltre i 50 megapixel non viene decodificata, così un file piccolo che dichiara dimensioni enormi non esaurisce la memoria.
- Ogni risposta che non è una pagina pubblica del mini-sito porta `X-Robots-Tag: noindex, nofollow`, compresi redirect al login, PDF, file .ics e link di pagamento.
- Il mini-sito di un'associazione sospesa risponde 404 su tutte le pagine.
- Le presenze in sede si anonimizzano dopo un anno, i log delle email e degli accessi falliti hanno una durata massima (vedi "Da sapere prima di aggiornare").

### Correzioni

- Un pagamento registrato in sede su una quota appena pagata da un altro operatore non sovrascrive più data e metodo: il rifiuto mostra la ricevuta esistente.
- Filtrare i soci per un gruppo dinamico eliminato non mostra più tutti i soci.
- L'import dei soci non sposta più la numerazione delle righe di errore quando il file contiene righe vuote.
- La stampa massiva delle tessere oltre il limite non tronca più in silenzio l'elenco.
- Le email di promozione dalla lista d'attesa partono solo quando la promozione è salvata davvero, non più prima di un annullamento della transazione.
- Con più pagamenti nello stesso momento ogni quota riceve la sua ricevuta: prima il calcolo del numero poteva andare in deadlock e la ricevuta non veniva emessa, pur con il pagamento registrato. Le ricevute prendono ora il numero da un contatore per associazione e anno, creato dall'aggiornamento a partire dal numero più alto già emesso.
- Su MariaDB 11.6 e successive, dove `innodb_snapshot_isolation` è attivo di default, l'emissione di tessere per pagamenti contemporanei non fallisce più con l'errore 1020.

### Dipendenze

- Laravel 13.45 e Symfony 8.2, con le librerie WebAuthn delle passkey (`web-auth/webauthn-lib` 5.3.17, `web-auth/cose-lib`, `spomky-labs/pki-framework`, `spomky-labs/cbor-php`) aggiornate: risolvono gli avvisi di sicurezza pubblicati dopo la 0.3.2 e segnalati da `composer audit`.

## [0.3.2] - 2026-11-16

Versione di sicurezza: raccoglie le correzioni del terzo audit del codice. Nessuna correzione è critica o alta; due erano di gravità media, le altre basse. Contiene una migration e nessuna nuova variabile di configurazione.

### Da sapere prima di aggiornare

- **Chiavi API globali sospese.** Prima della 0.3.1, eliminando un'associazione le sue chiavi API restavano senza associazione e diventavano globali, con accesso ai dati di tutte le associazioni. La 0.3.1 le ha marcate come globali insieme a quelle create apposta dal super admin, e nei dati non c'è modo di distinguerle. L'aggiornamento disattiva quindi tutte le chiavi globali presenti: il super admin riattiva dalla pagina Chiavi API solo quelle che riconosce. Fino ad allora un'integrazione che usa una chiave globale riceve 403 `key_disabled`. Le chiavi delle singole associazioni non cambiano.
- **Conferma pagamento delle pre-iscrizioni.** Il pulsante "Conferma pagamento" sui soci in attesa di pagamento crea quota pagata, ricevuta e movimento di prima nota, quindi richiede ora un permesso apposito, "Incasso allo sportello delle pre-iscrizioni" (`iscrizioni.incasso`), visibile nella pagina Ruoli e permessi. Lo hanno admin, Operatore, Presidente, Vicepresidente, Segretario, Tesoriere e Responsabile di sede: chi incassava allo sportello continua a farlo, e il Segretario resta con le quote in sola lettura. Consigliere e Volontario non lo hanno.
- **Documenti dei soci.** Il modulo Documenti dei soci richiede anche l'autorità sul socio: permesso di vedere i soci per elencare e scaricare, di modificarli per aggiungere. Il Volontario non vi accede più, il Tesoriere non può più caricare. Eliminare un documento dalla scheda socio richiede il permesso di eliminazione sui documenti. I ruoli personalizzati vanno ricontrollati.
- **Token API personali.** Dopo un recupero o cambio password, o una revoca delle sessioni, i token API dell'utente vengono eliminati e vanno rigenerati.

### Sicurezza

- Perimetro per sede rispettato da prenotazioni degli spazi, registro modifiche, scioglimento dei nuclei e riassegnazione delle tessere: chi è limitato a una sede non vede né modifica i dati delle altre.
- Le sessioni di account pubblici e soci si chiudono quando cambia la password o l'email viene verificata; anche il cookie "ricordami" decade.
- Il link "imposta password" dell'area soci parte al massimo una volta ogni 10 minuti verso lo stesso socio, con risposta identica per tutti.
- Il limite dei tentativi di accesso del pannello conta insieme le varianti accentate dello stesso indirizzo email.
- Un account pubblico con l'email non verificata non può inviare richieste di iscrizione; il cambio email dell'account non rivela più se un indirizzo è già registrato.
- L'avviso di accessi falliti ai super admin non rende più cliccabile il testo digitato da chi tenta l'accesso.
- La verifica pubblica della tessera tiene conto dello stato del socio: chi non è più attivo risulta "Socio non attivo", senza indicarne il motivo.
- Un webhook PayPal senza gli header di firma viene rifiutato prima di qualsiasi chiamata a PayPal con le credenziali dell'associazione.

### Correzioni

- Se l'elaborazione di un evento Stripe fallisce con un errore, il nuovo tentativo di Stripe viene elaborato invece di essere scartato come duplicato.
- Eliminare definitivamente un socio, anche con `cestino:svuota`, elimina i suoi documenti insieme ai file; `cestino:svuota` rimuove anche i documenti dei soci rimasti nel cestino oltre la soglia.
- Un nucleo che comprende un socio nel cestino si può sciogliere di nuovo.
- Le notifiche in coda usano subito le impostazioni SMTP aggiornate dell'associazione, senza riavviare il worker.

### Dipendenze

- Laravel 13.42, che risolve l'avviso di sicurezza sul Concurrency Process segnalato da `composer audit`.
