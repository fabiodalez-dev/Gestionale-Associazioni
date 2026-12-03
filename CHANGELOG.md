# Changelog

Le modifiche rilevanti di ogni versione. Le versioni precedenti alla 0.3.2 sono descritte nelle [release su GitHub](https://github.com/fabiodalez-dev/Gestionale-Associazioni/releases). Il dettaglio operativo per chi aggiorna è in [docs/AGGIORNAMENTI.md](docs/AGGIORNAMENTI.md).

## [Non rilasciato]

### Novità

- **Elezioni: avvisi ai soci.** Quando si aprono le candidature i soci con diritto di voto ricevono un'email con periodo, posti e link all'area soci: subito se l'elezione nasce a candidature già aperte, altrimenti il primo giorno del periodo con il nuovo comando giornaliero `elezioni:avvisa-candidature` (alle 8:15, nel cron già configurato). Dopo la proclamazione gli stessi soci ricevono il risultato con gli eletti. Ogni avviso parte una sola volta per elezione; se l'invio fallisce, lo stesso comando giornaliero lo ritenta. Se l'elenco degli aventi diritto dell'assemblea è già calcolato si avvisano loro, altrimenti i soci attivi.
- **Elezioni: ballottaggio.** Nuova regola di parità "Ballottaggio": se allo scrutinio l'ultimo posto è conteso da candidati a pari preferenze, l'elezione resta in attesa di ballottaggio invece di decidere per anzianità. La segreteria apre un secondo turno di voto, online e in sala, tra i soli candidati a pari preferenze e per i posti rimasti; chi ha già votato al primo turno vota di nuovo. A un'ulteriore parità prevale chi è iscritto da più tempo. Il verbale riporta anche il ballottaggio.
- **Elezioni: liste.** Una candidatura può indicare la lista di appartenenza, dalla segreteria o dall'area soci; sulla scheda i candidati sono raggruppati per lista.
- **Conflitti di interesse negli organi sociali.** L'elenco delle cariche attive mostra per ogni titolare se la dichiarazione annuale è "Dichiarato" o "Mancante" (anno della raccolta in corso, altrimenti anno corrente), con il link al registro dei conflitti. La colonna la vede solo chi ha accesso alle riunioni, come il registro. Con una raccolta in corso, la nuova nomina dalla pagina degli organi sociali o dalla proclamazione di un'elezione chiede subito la dichiarazione al nuovo titolare che non l'ha presentata, una volta sola: la richiesta vale come promemoria del mese.

### Aggiornamento

- Una migration aggiunge le colonne per turno di voto, ballottaggio, lista e avvisi alle tabelle delle elezioni. Le elezioni esistenti restano al primo turno, senza liste.
### Da sapere prima di aggiornare

- **Foto dei soci rielaborate.** Le foto vengono ora raddrizzate, ritagliate in 4:5 e salvate senza metadati EXIF/GPS. L'aggiornamento rielabora anche quelle già caricate con `php artisan soci:rielabora-foto`; chi aggiorna a mano lo lancia dopo `migrate`. Dettagli in [docs/AGGIORNAMENTI.md](docs/AGGIORNAMENTI.md).
- **Revisione inventariale delle attrezzature.** Da Inventario → Revisioni si apre una conta fisica su tutto l'inventario o su un perimetro (sede, categoria, spazio, ubicazione). All'apertura l'elenco viene congelato; i codici si leggono con la fotocamera, con un lettore USB o importando un file .txt/.csv del lettore. Ogni lettura conta un pezzo ed è classificata come trovata, fuori posto, in prestito, sconosciuta o ripetuta; il riepilogo torna sempre (attese = trovate + fuori posto + in prestito + mancanti). Alla chiusura il report PDF e CSV resta quello della conta, e solo l'admin dell'associazione può segnare come persi i pezzi mancanti: se mancano tutti l'attrezzatura passa allo stato "Perso", altrimenti si riduce la quantità, con una nota nel registro attività.
- **Codice inventario e categoria delle attrezzature.** Ogni attrezzatura ha un codice unico nell'associazione (ATT-000001, assegnato in automatico o inserito a mano) e una categoria facoltativa, entrambi visibili nell'elenco e usabili in ricerca e filtri. Il nuovo stato "Perso" si affianca a buono, da riparare e fuori uso.
- **Etichette adesive delle attrezzature.** Dall'inventario si selezionano le attrezzature e si stampa un PDF di etichette su fogli A4 (3 × 8, 3 × 7, 2 × 7, 2 × 4): un'etichetta per attrezzatura con nome, codice, codice a barre Code 128 per i lettori USB e QR che apre la nuova scheda dell'attrezzatura. Le revisioni inventariali accettano sia il codice sia l'URL letto dal QR.
- **Letture da file per check-in e appello.** Nella pagina del check-in eventi e nell'appello delle assemblee si può caricare il file .txt o .csv esportato da un lettore offline (un codice per riga, al massimo 2000). I codici sono riconosciuti come fa lo scanner (tessere, numeri tessera o socio, biglietti), un codice ripetuto nel file conta una volta sola, e al termine compare il riepilogo per esito con l'elenco delle righe non riuscite. Il check-in dal kiosk e quello pubblico restano invariati.

### Da sapere prima di aggiornare

- L'aggiornamento assegna un codice ATT-000001, ATT-000002… alle attrezzature già presenti, in ordine di inserimento e separatamente per ogni associazione.
### Da sapere prima di aggiornare

- **Nuovo ruolo "Addetto check-in" e permessi del check-in.** I permessi puntuali "Scanner, kiosk e presenze" (`checkin.view`) e "Registrare check-in e presenze" (`checkin.create`) arrivano con `app:aggiorna-permessi`, che l'updater esegue da solo; non serve una migration. Li hanno admin, Presidente, Vicepresidente e Segretario. Operatore e Responsabile di sede non li ricevono, perché aprirebbero anche l'appello delle assemblee, che resta nel modulo riunioni: continuano a usare scanner, kiosk e presenze con i permessi sugli eventi o sulle tessere, come chiunque usasse già lo scanner. La pagina dello scanner, prima aperta a qualsiasi utente del pannello, ora richiede uno di questi permessi: il Volontario, che non poteva comunque registrare ingressi, non la vede più.
- **Ricerca dei soci per telefono.** Una migration aggiunge ai soci la colonna `telefono_normalizzato` e la calcola per i numeri già presenti.

### Novità

- Ruolo **Addetto check-in**: scanner, kiosk, presenze degli eventi e appello delle assemblee, senza accesso ad anagrafica, quote, tessere ed export. Si assegna dalla pagina Ruoli e permessi come gli altri ruoli, si può combinare con altri ruoli e limitare per sede (l'addetto limitato a qualche sede non apre l'appello delle assemblee, che elenca gli aventi diritto di tutta l'associazione); i suoi permessi sono fissati nella matrice dei ruoli. Nel menu compare la voce "Check-in", e la pagina dello scanner elenca le assemblee vicine con il link all'appello.
- Ricerca globale (⌘K) dei soci: trova il socio per telefono in qualsiasi formato (`333 12 34 567`, `+393331234567`, `3331234567`), per numero di tessera, incollando l'URL del QR della tessera e per codice fiscale anche parziale e in minuscolo. Le corrispondenze esatte compaiono prima delle parziali; i risultati restano nel perimetro di sede dell'utente.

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
