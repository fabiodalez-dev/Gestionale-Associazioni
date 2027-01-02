# Gestionale Associazioni

Programma libero per gestire tutta la vita di un'associazione: soci e tesseramento, iscrizioni dal sito, quote e pagamenti, eventi con prenotazioni e biglietti, contabilità, assemblee e libri sociali, comunicazione, volontari, corsi e sport, spazi, mezzi e progetti. Una sola installazione serve molte associazioni; ognuna ha il proprio mini-sito pubblico su `/a/{slug}` dove i cittadini si iscrivono, prenotano e pagano, e un'area riservata per i soci.

Costruita con **Laravel 13 / PHP 8.4+**. Si installa anche su un **hosting condiviso senza terminale**: si carica il pacchetto via FTP, si apre il sito e un wizard fa il resto. Gli aggiornamenti si applicano **dalla dashboard**, con backup e rollback, sul modello dell'updater di [Pinakes](https://github.com/fabiodalez-dev/Pinakes).

![Dashboard](docs/screenshots/dashboard.png)

---

## Indice

- [Caratteristiche principali](#caratteristiche-principali)
- [Screenshot](#screenshot)
- [Funzionalità in dettaglio](#funzionalità-in-dettaglio)
- [Plugin](#plugin)
- [Requisiti](#requisiti)
- [Installazione](#installazione)
- [Aggiornamenti](#aggiornamenti)
- [Architettura](#architettura)
- [Sviluppo e test](#sviluppo-e-test)
- [Pubblicare una versione](#pubblicare-una-versione)
- [Sicurezza e privacy](#sicurezza-e-privacy)
- [Licenza](#licenza)

---

## Caratteristiche principali

- 🏢 **Più associazioni in una sola installazione** — dati separati per associazione; il super admin passa dall'una all'altra, le raggruppa con i **tag** e le confronta in un **quadro** con i soli numeri; le associazioni possono iscriversi da sole alla piattaforma, con conferma email e approvazione.
- 🌐 **Sito pubblico per ogni associazione** — eventi con ricerca e filtri, iscrizione dei soci, corsi, posizioni da volontario, donazioni, convenzioni, trasparenza, sostenitori, galleria e calendario, anche in inglese, tedesco, francese e spagnolo; eventi, corsi, convenzioni, volontariato, raccolte fondi, comunicazioni, trasparenza e iscrizione si possono mostrare **dentro il sito che l'associazione ha già**.
- 📝 **Iscrizioni** — modulo costruito dall'associazione, domande online e su carta, approvazione singola o in una **seduta del direttivo** con una sola delibera, termini e ricorso.
- 🎫 **Tesseramento** — tessere con QR e PDF, **editor per disegnarle**, invio per email, Apple Wallet e Google Wallet, scanner e kiosk, rinnovi online, anno solare o sociale con la data di inizio a scelta.
- 💶 **Quote e pagamenti** — Stripe, PayPal, Satispay, bonifico con QR, addebiti SEPA e contanti; riduzioni e codici sconto, più quote in un pagamento solo, solleciti, morosità e ricevute verificabili.
- 🗓️ **Eventi** — capienza e lista d'attesa, tariffe ed extra, acconto e saldo, biglietti con QR, presenze, serie, **dati dei partecipanti** e presa visione del regolamento, documenti PDF, annullo e rinvio con avvisi, rimborsi, attestati di partecipazione.
- 📊 **Economia** — prima nota automatica, **raccolte fondi con obiettivo** e donazioni sul sito, conti e casse, estratto conto da abbinare a quote, donazioni e rimborsi, **rimborsi ai volontari** anche a chilometri, ricevute numerate delle donazioni, **bonifici con un file per la banca**, fatture elettroniche, movimenti ricorrenti, previsione di cassa, preventivo, rendiconto per cassa, cinque per mille e fascicolo per il revisore.
- 📋 **Registro e governo dell'associazione** — libro soci, organi sociali, riunioni, assemblee con quorum, deleghe e **voto online**, anche a distanza, **passaggio di consegne** tra un direttivo e l'altro, elezioni, verbali firmati con un codice, consultazione dei libri sociali, dimissioni online, **copie archiviate dei registri** con codice di verifica e impronta.
- 🏅 **Sport, corsi e laboratori** — modalità ASD/SSD con certificati medici, tesseramenti e squadre; corsi, carnet e docenti anche per chi non fa sport.
- 🤝 **Organizzazione** — volontari e turni con sostituzioni, spazi prenotabili, inventario, **mezzi e fogli di viaggio**, progetti, bandi con il **fascicolo di rendicontazione**, CRM a colonne, beneficiari e servizi erogati.
- ⚖️ **Adempimenti** — registro dei volontari, RUNTS, protocollo, soglie di legge, safeguarding, infortuni, registri privacy e conservazione dei dati.
- ✉️ **Comunicazione** — email, quelle automatiche anche **nella lingua del socio**, newsletter, invii programmati, moduli online, sondaggi, discussioni tra soci, lettere ed etichette per chi non ha un'email, **canale Telegram**, dettatura vocale.
- 👤 **Area soci** — tessera, quote, prenotazioni, corsi, turni, documenti, assemblee e voto dal telefono, **messaggi e appuntamenti con la segreteria**, prestiti dell'attrezzatura, passaggi in auto, notifiche push; i tutori seguono i soci minorenni.
- 🔐 **Sicurezza** — doppio fattore anche obbligatorio per lo staff, accesso degli operatori con Google o con il proprio **SSO** (OpenID Connect), sessioni che scadono per inattività con un avviso prima, identità confermata per le azioni più delicate, ruoli e permessi per modulo e per sede, registro di tutte le attività, log per Fail2ban e CrowdSec, backup copiati fuori dal server e controllati.
- 🧩 **Estendibile** — **plugin** separati dal programma, attivi ovunque o solo in alcune associazioni; **API REST** con un permesso per ogni tipo di dato, webhook firmati e azioni verso altri programmi, per esempio n8n.
- 📦 **Installazione e aggiornamento senza terminale** — un pacchetto con tutto dentro, un wizard web e aggiornamenti dalla dashboard con verifica, backup e ripristino.

---

## Screenshot

Le immagini vengono da un'installazione di prova della 0.25: persone, associazioni e importi sono inventati. Un clic le apre a grandezza naturale.

### Soci, iscrizioni e tessere

<table>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/soci.png"><img src="docs/screenshots/soci.png" alt="Elenco dei soci, con filtri salvati e colonne a scelta"></a><br><sub>Elenco dei soci, con filtri salvati e colonne a scelta</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/richieste-iscrizione.png"><img src="docs/screenshots/richieste-iscrizione.png" alt="Domande di iscrizione da approvare, una per una o in una seduta del direttivo"></a><br><sub>Domande di iscrizione da approvare, una per una o in una seduta del direttivo</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/tessere.png"><img src="docs/screenshots/tessere.png" alt="Tessere dell'anno"></a><br><sub>Tessere dell'anno</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/tessera-disegno.png"><img src="docs/screenshots/tessera-disegno.png" alt="Editor per disegnare la tessera"></a><br><sub>Editor per disegnare la tessera</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/campagna-rinnovi.png"><img src="docs/screenshots/campagna-rinnovi.png" alt="Campagna rinnovi"></a><br><sub>Campagna rinnovi</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/modulo-iscrizione.png"><img src="docs/screenshots/modulo-iscrizione.png" alt="Costruttore del modulo di iscrizione"></a><br><sub>Costruttore del modulo di iscrizione</sub></td>
  </tr>
</table>

### Quote ed economia

<table>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/quote.png"><img src="docs/screenshots/quote.png" alt="Quote e pagamenti"></a><br><sub>Quote e pagamenti</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/prima-nota.png"><img src="docs/screenshots/prima-nota.png" alt="Prima nota"></a><br><sub>Prima nota</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/previsione-cassa.png"><img src="docs/screenshots/previsione-cassa.png" alt="Previsione di cassa"></a><br><sub>Previsione di cassa</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/statistiche.png"><img src="docs/screenshots/statistiche.png" alt="Statistiche annuali"></a><br><sub>Statistiche annuali</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/estratto-conto.png"><img src="docs/screenshots/estratto-conto.png" alt="Estratto conto della banca, con le proposte di abbinamento"></a><br><sub>Estratto conto della banca, con le proposte di abbinamento</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/rimborsi-volontari.png"><img src="docs/screenshots/rimborsi-volontari.png" alt="Rimborsi ai volontari, anche a chilometri"></a><br><sub>Rimborsi ai volontari, anche a chilometri</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/verifica.png"><img src="docs/screenshots/verifica.png" alt="Verifica pubblica della ricevuta di una donazione"></a><br><sub>Verifica pubblica della ricevuta di una donazione</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/bando.png"><img src="docs/screenshots/bando.png" alt="Bando con le spese da rendicontare e il fascicolo da scaricare"></a><br><sub>Bando con le spese da rendicontare e il fascicolo da scaricare</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/bonifici.png"><img src="docs/screenshots/bonifici.png" alt="Rimborsi e fatture da pagare con un file per la banca"></a><br><sub>Rimborsi e fatture da pagare con un file per la banca</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/pratica-runts.png"><img src="docs/screenshots/pratica-runts.png" alt="Pratica del RUNTS, con lo ZIP da scaricare"></a><br><sub>Pratica del RUNTS, con lo ZIP da scaricare</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/solleciti.png"><img src="docs/screenshots/solleciti.png" alt="Solleciti per tutto ciò che è da pagare"></a><br><sub>Solleciti per tutto ciò che è da pagare</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/nuova-prenotazione.png"><img src="docs/screenshots/nuova-prenotazione.png" alt="Prenotazione di un evento fatta dalla segreteria"></a><br><sub>Prenotazione di un evento fatta dalla segreteria</sub></td>
  </tr>
</table>

### Eventi, corsi e sport

<table>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/eventi.png"><img src="docs/screenshots/eventi.png" alt="Eventi e prenotazioni"></a><br><sub>Eventi e prenotazioni</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/calendario.png"><img src="docs/screenshots/calendario.png" alt="Calendario"></a><br><sub>Calendario</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/corsi.png"><img src="docs/screenshots/corsi.png" alt="Corsi"></a><br><sub>Corsi</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/certificati-medici.png"><img src="docs/screenshots/certificati-medici.png" alt="Certificati medici e scadenze"></a><br><sub>Certificati medici e scadenze</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/dati-partecipanti.png"><img src="docs/screenshots/dati-partecipanti.png" alt="Dati chiesti a chi prenota ed elenco dei partecipanti"></a><br><sub>Dati chiesti a chi prenota ed elenco dei partecipanti</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/pagine-nel-sito.png"><img src="docs/screenshots/pagine-nel-sito.png" alt="Pagine pubbliche da mostrare nel sito dell'associazione"></a><br><sub>Pagine pubbliche da mostrare nel sito dell'associazione</sub></td>
  </tr>
</table>

### Assemblee e organizzazione

<table>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/assemblea.png"><img src="docs/screenshots/assemblea.png" alt="Assemblea dei soci"></a><br><sub>Assemblea dei soci</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/scadenzario.png"><img src="docs/screenshots/scadenzario.png" alt="Scadenzario unico"></a><br><sub>Scadenzario unico</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/volontari-turni.png"><img src="docs/screenshots/volontari-turni.png" alt="Volontari e turni"></a><br><sub>Volontari e turni</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/mezzi.png"><img src="docs/screenshots/mezzi.png" alt="Mezzi e fogli di viaggio"></a><br><sub>Mezzi e fogli di viaggio</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/crm.png"><img src="docs/screenshots/crm.png" alt="Contatti a colonne"></a><br><sub>Contatti a colonne</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/registro-modifiche.png"><img src="docs/screenshots/registro-modifiche.png" alt="Registro delle modifiche"></a><br><sub>Registro delle modifiche</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/richieste-segreteria.png"><img src="docs/screenshots/richieste-segreteria.png" alt="Richieste dei soci alla segreteria"></a><br><sub>Richieste dei soci alla segreteria</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/passaggio-consegne.png"><img src="docs/screenshots/passaggio-consegne.png" alt="Passaggio di consegne di chi lascia una carica"></a><br><sub>Passaggio di consegne di chi lascia una carica</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/appuntamenti.png"><img src="docs/screenshots/appuntamenti.png" alt="Appuntamenti con la segreteria"></a><br><sub>Appuntamenti con la segreteria</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/prestiti-soci.png"><img src="docs/screenshots/prestiti-soci.png" alt="Prestiti chiesti dai soci"></a><br><sub>Prestiti chiesti dai soci</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/copie-archiviate.png"><img src="docs/screenshots/copie-archiviate.png" alt="Protocollo di un anno finito, con la copia archiviata"></a><br><sub>Protocollo di un anno finito, con la copia archiviata</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/registro-volontari.png"><img src="docs/screenshots/registro-volontari.png" alt="Registro dei volontari, con chi manca ancora"></a><br><sub>Registro dei volontari, con chi manca ancora</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/checkin-senza-rete.png"><img src="docs/screenshots/checkin-senza-rete.png" alt="Check-in dal telefono senza rete: le letture aspettano"></a><br><sub>Check-in dal telefono senza rete: le letture aspettano</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/campanella.png"><img src="docs/screenshots/campanella.png" alt="Campanella con tutto quello che c'è da gestire"></a><br><sub>Campanella con tutto quello che c'è da gestire</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/uscita.png"><img src="docs/screenshots/uscita.png" alt="Uscita con difficoltà, equipaggiamento e accessibilità"></a><br><sub>Uscita con difficoltà, equipaggiamento e accessibilità</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/segnalazioni.png"><img src="docs/screenshots/segnalazioni.png" alt="Segnalazioni raccolte con un modulo, con lo stato di ognuna"></a><br><sub>Segnalazioni raccolte con un modulo, con lo stato di ognuna</sub></td>
  </tr>
</table>

### Sito pubblico dell'associazione

<table>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/frontend-home.png"><img src="docs/screenshots/frontend-home.png" alt="Home"></a><br><sub>Home</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/frontend-eventi.png"><img src="docs/screenshots/frontend-eventi.png" alt="Eventi"></a><br><sub>Eventi</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/frontend-corsi.png"><img src="docs/screenshots/frontend-corsi.png" alt="Corsi"></a><br><sub>Corsi</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/frontend-iscriviti.png"><img src="docs/screenshots/frontend-iscriviti.png" alt="Modulo di iscrizione"></a><br><sub>Modulo di iscrizione</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/raccolta-obiettivo.png"><img src="docs/screenshots/raccolta-obiettivo.png" alt="Raccolta fondi con obiettivo e donazione"></a><br><sub>Raccolta fondi con obiettivo e donazione</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/protocollo.png"><img src="docs/screenshots/protocollo.png" alt="Protocollo, con i termini per rispondere"></a><br><sub>Protocollo, con i termini per rispondere</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/telegram.png"><img src="docs/screenshots/telegram.png" alt="Anteprima di un evento per il canale Telegram"></a><br><sub>Anteprima di un evento per il canale Telegram</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/ricerca-globale.png"><img src="docs/screenshots/ricerca-globale.png" alt="Ricerca globale tra pagine e dati"></a><br><sub>Ricerca globale tra pagine e dati</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/risultati-progetto.png"><img src="docs/screenshots/risultati-progetto.png" alt="Risultati di un progetto, con il traguardo"></a><br><sub>Risultati di un progetto, con il traguardo</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/passkey.png"><img src="docs/screenshots/passkey.png" alt="Accesso del socio con impronta, volto o codice del telefono"></a><br><sub>Accesso del socio con impronta, volto o codice del telefono</sub></td>
  </tr>
</table>

### Amministrazione della piattaforma

<table>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/associazioni.png"><img src="docs/screenshots/associazioni.png" alt="Associazioni, raggruppate con i tag"></a><br><sub>Associazioni, raggruppate con i tag</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/plugin.png"><img src="docs/screenshots/plugin.png" alt="Plugin, qui attivo solo nelle associazioni «Sportive»"></a><br><sub>Plugin, qui attivo solo nelle associazioni «Sportive»</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/aggiornamenti.png"><img src="docs/screenshots/aggiornamenti.png" alt="Aggiornamenti dalla dashboard"></a><br><sub>Aggiornamenti dalla dashboard</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/configurazioni.png"><img src="docs/screenshots/configurazioni.png" alt="Configurazioni dell'associazione"></a><br><sub>Configurazioni dell'associazione</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/login.png"><img src="docs/screenshots/login.png" alt="Accesso degli operatori, anche con l'SSO dell'associazione"></a><br><sub>Accesso degli operatori, anche con l'SSO dell'associazione</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/accesso-sso.png"><img src="docs/screenshots/accesso-sso.png" alt="Configurazione di OpenID Connect"></a><br><sub>Configurazione di OpenID Connect</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/permessi-api.png"><img src="docs/screenshots/permessi-api.png" alt="Permessi delle chiavi API"></a><br><sub>Permessi delle chiavi API</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/prova-webhook.png"><img src="docs/screenshots/prova-webhook.png" alt="Prova di un webhook con dati simulati"></a><br><sub>Prova di un webhook con dati simulati</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/quadro-associazioni.png"><img src="docs/screenshots/quadro-associazioni.png" alt="Quadro di tutte le associazioni, solo numeri"></a><br><sub>Quadro di tutte le associazioni, solo numeri</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/passaggi-auto.png"><img src="docs/screenshots/passaggi-auto.png" alt="Passaggi in auto per un evento"></a><br><sub>Passaggi in auto per un evento</sub></td>
  </tr>
</table>

### Installazione guidata

<table>
  <tr>
    <td width="50%" valign="top"><a href="docs/screenshots/installer-requisiti.png"><img src="docs/screenshots/installer-requisiti.png" alt="Requisiti del server"></a><br><sub>Requisiti del server</sub></td>
    <td width="50%" valign="top"><a href="docs/screenshots/installer-database.png"><img src="docs/screenshots/installer-database.png" alt="Configurazione del database"></a><br><sub>Configurazione del database</sub></td>
  </tr>
</table>

---

## Funzionalità in dettaglio

### Soci
Anagrafica completa con stati (in attesa, attivo, sospeso, radiato…), tipi e categorie, sedi, tag, gruppi dinamici, filtri salvati, ricerca globale ⌘K su dati e pagine, note interne, storico attività, documenti del socio, foto. **Campi personalizzati** di nove tipi (testo, email, telefono, numero, data, url, area di testo, scelta, casella) con validazione per tipo, obbligatorietà separata per segreteria e modulo pubblico, modificabili anche con dati già inseriti. Dati di nascita ricavati dal codice fiscale, città, provincia e CAP dal dataset dei comuni, ricerca globale anche per telefono, tessera e QR. Import CSV/Excel con mappatura delle colonne, anteprima, aggiornamento dei soci già presenti, avanzamento a blocchi e storico delle importazioni con il CSV degli errori da reimportare, export CSV/Excel, elenco dei **soci che non si vedono** da mesi, rilevazione e unione dei duplicati, azioni in blocco, nuclei familiari, soci minorenni con tutore, cestino con ripristino, registro delle modifiche per area, con esportazioni, invii, cambi di cariche, durata a scelta ed esportazione CSV, controllo di integrità dei dati con riparazione guidata.

### Iscrizioni dal sito
Ogni associazione costruisce il proprio modulo (`/a/{slug}/iscriviti`): campi standard da mostrare o nascondere, campi personalizzati, obbligatorietà, testi e consensi. La richiesta crea un socio preiscritto e arriva agli admin con tutti i dati della persona in vista; approvazione con delibera, tessera e quota in un clic (email di benvenuto con link di pagamento), oppure rifiuto motivato. Modalità diretta senza approvazione. Preiscrizione da QR di invito, anche senza account. Richieste di modifica dati dall'area soci con approvazione. Sito e moduli anche in **inglese, tedesco, francese e spagnolo**, a scelta dell'associazione. Le domande su carta entrano con le altre nella **seduta di ammissione** del direttivo: una sola delibera per tutti i nomi, anno della quota in base alla data della delibera, termine per decidere, ricorso e scheda «Non ammesso» per chi è respinto; a fine anno si può ammettere direttamente per l'anno dopo. All'allegato con i nuovi soci si può aggiungere il motivo dei rigetti. Nel modulo si collegano Statuto e informativa e si calcola il codice fiscale.

### Tessere e rinnovi
Tessere con numero progressivo, QR e PDF in A4, CR80 o A4 da 10 biglietti, da un modello o da un **editor grafico** con sfondo, testi anche in maiuscolo, logo, foto e QR da trascinare, invio per email con un link al PDF, verifica pubblica (HTML e JSON), scanner, kiosk, lettori di codici USB, ricerca per nome e file dei lettori offline per il check-in, ruolo Addetto check-in, registro delle presenze in sede con kiosk all'ingresso, tessere automatiche all'approvazione. L'anno può essere quello solare o un anno sociale con giorno e mese di inizio scelti dall'associazione. Rinnovo dall'area soci con pagamento online, campagna rinnovi per l'anno in corso o per il successivo, con email personalizzate e promemoria multi-step, apertura del nuovo anno sociale con generazione delle quote, termine per pagare scelto dall'associazione per nuovi soci e rinnovi, stampa massiva (in coda oltre le 500 tessere, con il link allo ZIP), storico tesseramento esportabile.

### Quote e pagamenti
Quote per anno e tipo socio, pagamento registrato in sede o online (Stripe, PayPal, Satispay, credenziali per associazione), link pubblico di pagamento, ricevute PDF numerate con codice di verifica pubblica (anche per le prenotazioni degli eventi), **solleciti per ogni pagamento** contati quota per quota, quote annullate con un motivo senza cancellarle, webhook idempotenti, pagamenti doppi messi da parte per la verifica. **Estratto conto del socio** con saldo, storni ed export, anche nell'area soci. Ogni incasso finisce in prima nota. **Bonifico** con codice, causale e QR, riduzioni per famiglia, età e periodo, codici sconto, **un pagamento solo per più quote**, decadenza per morosità con preavviso e bozza di delibera.

### Eventi
Eventi pubblici o riservati ai soci, bozze, catalogo pubblico con ricerca e filtri, immagine per i social generata per ogni evento, capienza con **lista d'attesa e promozione automatica**, prenotazioni con o senza approvazione, anche **fatte dalla segreteria** per chi non ha un account, eventi a pagamento con conferma offline o online, biglietti PDF con QR e check-in la sera dell'evento (doppio passaggio rifiutato), dal telefono **anche senza rete**, partecipanti e foglio presenze, serie ricorrenti modificabili in blocco, feedback post-evento solo a chi ha partecipato, galleria pubblica o privata, budget e spese, sincronizzazione con Google Calendar, export ICS e **calendario pubblico** a cui abbonarsi, anche con il mini-sito spento. Più **tariffe ed extra** per evento, acconto e saldo, **annullo e rinvio** con avviso a chi ha prenotato, rimborsi anche online, attestati di partecipazione con codice di verifica. Per ogni evento si caricano **documenti PDF** e si sceglie che cosa chiedere a chi prenota: nome di ogni partecipante, codice fiscale, data di nascita, telefono, conferma di aver letto condizioni e regolamento, con elenco ed esportazione per la segreteria. Per le uscite, coordinate del ritrovo su OpenStreetMap, tracce GPX, **scheda dell'uscita** con difficoltà, equipaggiamento e accessibilità, contatto di emergenza e foglio per l'accompagnatore, che dice chi è socio con tessera valida e chi viaggia in quale auto. Dalla scheda si scrive a tutti gli iscritti.

### Economia
Prima nota con categorie, giustificativi e movimenti automatici da quote, prenotazioni e donazioni, **conti e casse** con giroconti e commissioni dei pagamenti online, **estratto conto bancario** (CSV, Excel, CAMT.053 e PayPal), un conto alla volta, da abbinare a quote, fatture, donazioni e rimborsi, addebiti SEPA, **movimenti ricorrenti** da confermare, **previsione di cassa** a 3, 6 o 12 mesi, esercizio anche non solare con chiusura dell'anno, report economico per anno con export, **rendiconto per cassa** degli enti del Terzo settore (Modelli D ed E) in PDF con controllo di quadratura, rendiconto del **cinque per mille** con scadenze, **fatture elettroniche** in XML da caricare a mano e fatture dei fornitori importate dal file, donazioni dal sito pubblico anche ricorrenti, **ricevuta numerata** con verifica pubblica, riepilogo annuale per il donatore e file per il 730 precompilato, raccolte fondi con rendiconto, obiettivo e pagina sul sito per donare, **rimborsi ai volontari** chiesti dall'area soci o registrati dalla segreteria, con chilometri a tariffa deliberata e nota spese in PDF, **bonifici** a volontari e fornitori con un file SEPA per la banca e avviso se l'IBAN di una fattura è diverso dal solito, preventivo a confronto con il consuntivo, scadenzario unificato, solleciti, **fascicolo dell'esercizio** per il revisore, che ha un accesso di sola lettura.

### Sport, corsi e laboratori
La modalità ASD/SSD è spenta di default; accesa, aggiunge il menu **Sport**. Certificati medici con tipo e scadenza, promemoria al socio e al tutore, controllo al check-in (avviso o rifiuto) e verifica di quelli caricati dai moduli pubblici. Tesseramento a stagione sportiva (es. 2026/27) usato in tessere, quote, rinnovi e KPI. Qualifica del socio (socio, solo tesserato, entrambi), affiliazioni e tesseramenti sportivi. Corsi e centri estivi con lezioni come eventi riservati, capienza e lista d'attesa, piani a periodo, anche a rate uguali o con importi e date scelti a mano, e carnet scalati al check-in delle lezioni, quote per categoria separate dalla quota associativa. Istruttori con corsi, ore proposte dalle lezioni svolte, compensi a ore, a lezione o in percentuale, uscita in prima nota e riepilogo annuale con soglie scelte dall'associazione. Firma elettronica semplice e certificato nei moduli di iscrizione. Ricevute con chi ha pagato (il tutore per i minorenni), nota per la detrazione, piede e scorporo dell'IVA scritti dall'associazione con il consulente, natura istituzionale o commerciale di corsi, categorie e movimenti con il report diviso per natura e il **riepilogo IVA** anche in CSV. Squadre con convocazioni e risposta dell'atleta o del tutore, rimborsi forfettari dei volontari sportivi. In dashboard certificati da sistemare, lezioni di oggi con chi le tiene e carnet in esaurimento.

Corsi, piani, carnet, docenti e compensi si accendono anche **senza la modalità sportiva**, per associazioni culturali, circoli e pro loco. I corsi si mostrano sul sito con iscrizione online, chi insegna fa l'appello dalla sua area, e per i minori c'è una scheda riservata con le persone autorizzate al ritiro.

### Registro e governance
Libro soci ufficiale in PDF ed Excel, cessazioni formali con delibera, organi sociali e cariche con mandati in scadenza, riunioni del direttivo (convocazione, presenze, votazioni, bozza del verbale), **assemblee dei soci** (elenco degli aventi diritto con quota pagata, appello con lettura della tessera, quorum in prima e seconda convocazione, maggioranze per punto con esito calcolato, deleghe dall'area soci o dalla segreteria con limite per delegato, voto online dallo smartphone palese o segreto anche per i deleganti, collegamento alla videoconferenza e documenti per i soli convocati), **elezioni** degli organi (avviso email ai soci all'apertura delle candidature, candidature dall'area soci anche per liste, scheda segreta con preferenze, scrutinio con schede cartacee e regola di parità o ballottaggio tra i candidati a pari preferenze, proclamazione che aggiorna le cariche e comunica il risultato ai soci), **conflitti di interesse** (dichiarazione annuale dei titolari di cariche con raccolta e promemoria, stato della dichiarazione nell'elenco delle cariche e richiesta automatica ai nuovi titolari, conflitti per punto che escludono dal voto, registro PDF), verbali numerati con firmatari e approvazione, archivio delle decisioni, adempimenti ricorrenti con promemoria, documenti con cestino e link temporanei, sezione pubblica **Trasparenza**. Modelli di delibera pronti, **verbali firmati con un codice** ricevuto via email, libro dei verbali, consultazione dei libri sociali su richiesta del socio, dimissioni online, presa visione di informativa e regolamenti. Quando qualcuno lascia una carica, il **passaggio di consegne** elenca ciò che ha in mano, lo affida ad altri e finisce con un verbale. Protocollo, libro soci e registro dei volontari si salvano in **copie archiviate** in PDF, con codice, QR e impronta da verificare.

### Organizzazione
Volontari con mansioni, disponibilità, turni a posti limitati, candidature dal sito e dall'area soci, **sostituzioni e scambi di turno**, conferme, presenze, registro ore e attestato PDF. Per i turni all'aperto, punto di ritrovo sulla mappa e relazione finale con foto. Spazi con prenotazioni, anche dei soci e a pagamento, rilevazione dei conflitti e **calendario delle chiusure** per sede con le festività italiane, che vale anche per scadenze, promemoria e prestiti. Attrezzature con codice inventario, categorie, etichette con codice a barre e QR, prestiti con proroga, anche chiesti dai soci, e **revisione inventariale** con fotocamera, lettore USB o file; controlli e interventi con promemoria; **mezzi** con chilometri e fogli di viaggio dal telefono. Progetti con milestone, avanzamento e report PDF. CRM a colonne (kanban), contatti esterni, sponsor con sezione pubblica, referral porta-un-amico, statistiche annuali con confronto e PDF, **bilancio sociale** annuale con le sezioni delle linee guida, dati calcolati dal gestionale, testi per sezione, approvazione con il verbale e pubblicazione in Trasparenza.

### Servizi ai soci
Tessera in Apple Wallet e Google Wallet, notifiche sul telefono insieme alle email automatiche, convenzioni in area soci e sul sito, taglie e consegna di divise e materiale, documenti da firmare con un codice ricevuto via email o SMS. Dall'area soci ci si iscrive ai corsi, si prenotano gli spazi, si leggono i documenti riservati ai soci, si risponde alle convocazioni e si scaricano gli attestati. Un tutore segue dal suo account i soci minorenni. Dall'area soci si **scrive alla segreteria**, che affida la richiesta, risponde e la chiude, e si **prende un appuntamento** negli orari in cui riceve. Si chiedono in **prestito** le attrezzature delle categorie scelte dall'associazione, con coda e proroga, e per eventi e gare si offrono o si prendono **passaggi in auto**. Chi dimentica la password entra con un link via email, se l'associazione lo permette.

### Adempimenti
Registro dei volontari con polizze ed elenco per l'assicurazione, confrontato con turni e cessazioni, **protocollo della corrispondenza** con lettura delle PEC, termini per rispondere, promemoria e collegamenti tra registrazioni, pratiche per RUNTS e Registro delle attività sportive con termini, dati pronti e **uno ZIP con i documenti**, safeguarding per ASD e SSD con segnalazioni riservate, registri dei trattamenti e delle violazioni dei dati (GDPR), bandi con preventivo, rendiconto e **fascicolo** con i giustificativi. I progetti mostrano i **risultati** raggiunti, anche in Trasparenza e nel bilancio sociale. I termini sono nello scadenzario. L'invio ai portali pubblici si fa a mano. Formazione e abilitazioni con scadenze, registro degli infortuni con il termine per la denuncia, lotterie, tombole e pesche con i limiti e le comunicazioni previste, tempi di conservazione e richieste sui dati personali, **beneficiari e servizi erogati** con dati cifrati, valore delle ore di volontariato, **soglie di legge** secondo il tipo di ente (ODV, APS, altro ETS) e controlli fiscali del Terzo settore: segnali da portare al consulente, non un parere.

### Comunicazione
SMTP per associazione, layout email brandizzato, template modificabili e traducibili in inglese, tedesco, francese e spagnolo, centro anteprime, coda con retry e log, notifiche di piattaforma. Annunci in bacheca, convocazioni di assemblea con email ai soci, **proposte dei soci** con raccolta di adesioni, soglia configurabile e inserimento nell'ordine del giorno, newsletter con anteprima e opt-out (doppio), sondaggi votabili dall'area soci e dagli account, **discussioni tra soci** per spazi tematici (anche per tag) con regolamento, segnalazioni, moderazione e riepilogo email, auguri di compleanno, contatti rapidi. **Moduli online** con dodici tipi di domanda, file, firma e **punto sulla mappa** per le segnalazioni, con istruttoria riservata, anche dentro il sito dell'associazione, **invii programmati**, elenco degli indirizzi che non funzionano, controllo del dominio di posta (SPF, DKIM e DMARC), lettere ed etichette in PDF, riepilogo settimanale per chi amministra, comunicazioni, eventi, raccolte fondi e posizioni di volontariato sul **canale Telegram** con un pulsante, anche con l'immagine, **dettatura vocale** dei testi lunghi, facoltativa e con l'audio che resta sul dispositivo.

### Piattaforma e amministrazione
Registrazione autonoma delle associazioni (conferma email, revisione del super admin), sedi e **perimetro per sede** (operatori che vedono solo la propria sede), amministratori su invito, ruoli dell'associazione (presidente, tesoriere, segretario…, fino all'addetto al check-in che usa solo scanner, kiosk, presenze e appello) con matrice dei permessi, configurazioni (dati, logo, tesseramento, campi obbligatori, pagamenti, email, moduli pubblici), impostazioni di sistema, audit accessi, job falliti, cestino unificato, health check, **manuale operativo** interno (procedure per sezione, checklist da spuntare, collegamento agli adempimenti, guide per i soci, storico delle revisioni), calendario personale .ics per staff e soci, backup pianificati, API REST v1 (Sanctum e chiavi API) con lettura e scrittura separate per ogni tipo di dato: soci, note, domande di iscrizione, tessere e ricevute in PDF, quote, eventi, prenotazioni, donazioni, moduli, attività, protocollo, richieste alla segreteria, appuntamenti, annunci, verbali, registri archiviati ed estratto conto, con documentazione OpenAPI; **webhook in uscita** firmati, in una coda a parte dalle email, con prove su dati simulati e rinvio di quelli falliti, sitemap, `robots.txt`, dati strutturati e `llms.txt` per i motori di ricerca, pagine provate alla larghezza di un telefono, app installabile (PWA), codice pronto per **incorporare le pagine pubbliche** nel sito dell'associazione. **Esportazione completa** di un'associazione e importazione in un'altra installazione, modelli di esportazione con le colonne chieste da un ente, pagina dei **backup**, verificati appena fatti, con copia su FTP, SFTP o S3, controllo dei backup nella pagina di salute, log di sicurezza per Fail2ban e CrowdSec, reverse proxy, doppio fattore obbligatorio per lo staff, elenco dei dispositivi connessi, accesso degli operatori con Google o con un provider **OpenID Connect** (Keycloak, Authentik, Authelia, Zitadel…), anche solo per alcuni gruppi, inviti accettati senza password, uscita avvisata dal provider e opzione «Solo SSO», **passkey** per i soci e passaggio dal pannello all'area soci senza un secondo accesso, testo grande e contrasto alto, testo sempre leggibile sul colore dell'associazione, riordino anche da tastiera, grafici con i dati in tabella, finestre con un nome per i lettori di schermo. **Immagine Docker** ufficiale con aggiornamento per tag. Chi gestisce più associazioni le raggruppa con i **tag**, per filtrare l'elenco e per decidere dove vale un plugin, e vede in un **quadro** soci, scadenze, adempimenti in ritardo, email non partite, tessere e quote di ognuna.

---

## Plugin

Chi ha bisogno di una funzione sua la aggiunge **senza modificare il gestionale**: un plugin è una cartella dentro `plugins/`, che gli aggiornamenti non toccano. Può avere pagine, voci di menu, tabelle, permessi, impostazioni e attività pianificate.

- Il super admin lo accende dalla pagina «Plugin». Prima il gestionale lo prova: se non funziona resta spento, con il motivo.
- Vale in **tutte** le associazioni oppure **solo in alcune**, scelte per tag o una per una. Chi entra in un tag riceve i suoi plugin e chi esce li perde; i dati restano.
- Dove non vale spariscono voci, pulsanti, permessi e pagine, anche per il super admin.
- Nessun plugin è incluso nel pacchetto. È codice che legge i dati di tutte le associazioni: installa solo quelli di chi conosci e fai prima un backup.

La guida per installarli e scriverli, con un esempio completo, è in [docs/PLUGIN.md](docs/PLUGIN.md).

---

## Requisiti

- PHP **8.4 o successivo** con `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `curl`, `fileinfo`, `gd`, `exif`, `zip`, `intl`. Con Composer serve anche `ftp` (è nella maggior parte delle installazioni); se non puoi averla aggiungi `--ignore-platform-req=ext-ftp`: manca solo la copia dei backup via FTP
- **MySQL 5.7.8+** o **MariaDB 10.2.7+** (colonne `json`, collation `utf8mb4_unicode_ci`); consigliato MySQL 8
- Consigliato: un cron ogni minuto (vedi sotto). Non è obbligatorio: senza, le attività programmate partono dalle visite al sito
- Solo per lavorare sui sorgenti: Composer 2, Node.js 22 e npm

---

## Installazione

### Su hosting condiviso, senza terminale (consigliato)

1. Scarica `gestionale-associazioni-vX.Y.Z.zip` dall'ultima [release](https://github.com/fabiodalez-dev/Gestionale-Associazioni/releases): contiene già tutto (`vendor/`, asset compilati), non serve né Composer né npm.
2. Estrai lo zip: trovi una cartella `gestionale-associazioni/`. Carica via FTP o File Manager **il contenuto** di quella cartella in `public_html` (l'app risponde su `https://tuodominio.it`), oppure l'intera cartella (risponde su `https://tuodominio.it/gestionale-associazioni`).
3. Nel pannello dell'hosting seleziona **PHP 8.4 o successivo** e crea un database MySQL con un utente.
4. Apri il sito nel browser: parte il wizard `/install`, che crea `.env` e chiave dell'applicazione, verifica i requisiti, inietta lo schema nel database e crea la prima associazione con il super admin. La creazione del super admin chiude l'installazione ed entra subito nel gestionale.
5. La pagina di benvenuto mostra il comando per il cron (cPanel → Cron Jobs, ogni minuto), già con il percorso dell'app: è consigliato perché manda le email in coda, i promemoria e i backup puntuali anche quando nessuno apre il sito. Il server di posta si configura da Impostazioni di sistema → Email: finché non lo fai la dashboard lo ricorda.

Il `.htaccess` nella radice fa passare tutte le richieste da `public/`; `app/`, `storage/`, `vendor/` e `.env` non sono raggiungibili dal browser e ogni cartella interna ha il proprio `.htaccess` di diniego, valido anche senza mod_rewrite (in quel caso l'app risponde su `/public/`). Se puoi scegliere la document root, puntala a `public/`.

Se la home risponde ma `/install`, `/login` e le altre pagine danno **errore 500** (succede su IONOS, dove la document root è un symlink), controlla che sul server ci siano i `.htaccess` di una versione 0.2.1 o successiva, **sia quello di radice sia `public/.htaccess`**: le versioni precedenti usavano riscritture relative che su quegli hosting falliscono. Molti client FTP nascondono i file che iniziano con il punto: abilita la visualizzazione dei file nascosti prima di caricare. Per verificare che PHP e l'app funzionino a prescindere dal `.htaccess`, apri `https://tuodominio.it/public/index.php/install`. L'app lo controlla anche da sola: la pagina di benvenuto alla fine dell'installazione e il controllo "Riscrittura degli URL" nella pagina di salute (`/health`) chiamano `/up` e `/public/index.php/up` e dicono quale `.htaccess` ricaricare; se il server non riesce a chiamare sé stesso il controllo risulta non verificabile, senza allarme.

Lo schema non viene creato eseguendo le migration a runtime ma importando `database/installer/schema.sql`, un dump del database vuoto (struttura più registro delle migration) eseguito istruzione per istruzione via PDO: funziona anche senza `exec()` né client `mysql`, in pochi secondi, sempre uguale. Le tabelle dell'applicazione già presenti vengono ricreate vuote solo dietro conferma esplicita; un database con un'installazione completa non viene mai toccato dal wizard; le tabelle estranee restano intatte. Dettagli in [docs/INSTALLER.md](docs/INSTALLER.md).

### Con Docker

Immagine per `amd64` e `arm64` su `ghcr.io/fabiodalez-dev/gestionale-associazioni`, con un [`docker-compose.yml`](docker-compose.yml) che comprende database, attività programmate e coda delle email. Compila le variabili nel file `.env`:

```bash
docker compose up -d --wait
docker compose exec app php artisan app:installa
```

Il container gira senza privilegi e con il codice in sola lettura; si aggiorna cambiando il tag, non dalla pagina «Aggiornamenti». Istruzioni complete, variabili, aggiornamento e backup in [docs/DOCKER.md](docs/DOCKER.md).

### Da sorgenti

```bash
git clone https://github.com/fabiodalez-dev/Gestionale-Associazioni.git
cd Gestionale-Associazioni
composer install --no-dev
npm install && npm run build
```

Apri `/install` nel browser (in sviluppo con `php artisan serve --no-reload`: il wizard scrive il `.env` e senza quell'opzione il server di sviluppo si riavvierebbe a metà richiesta).

In alternativa, installazione manuale da terminale (l'ultimo comando crea la prima associazione e il super amministratore):

```bash
composer install --no-dev
cp .env.example .env
php artisan key:generate
# configura APP_ENV=production, APP_DEBUG=false, LOG_LEVEL=warning, APP_URL e DB_* nel .env
php artisan migrate --force
php artisan db:seed --class=RolesSeeder --force
npm install && npm run build
php artisan storage:link
php artisan app:installa
```

Per un ambiente di sviluppo `php artisan migrate --seed` aggiunge anche utenti e dati dimostrativi con password `password` (`superadmin@example.com`, `admin@associazione-demo.test`): il seeder li crea solo con `APP_ENV=local` o `testing`.

### Avvio e attività in background

```bash
php artisan serve            # applicazione
php artisan queue:work --queue=default,stampa   # coda email, job e stampa massiva
# cron: * * * * * php artisan schedule:run
```

Su hosting condiviso, dove un worker permanente non si può tenere acceso, basta un cron ogni minuto:

```bash
cd /home/utente/public_html && php artisan schedule:run >> /dev/null 2>&1 && php artisan queue:work --queue=default,stampa --stop-when-empty --max-time=50 >> /dev/null 2>&1
```

Le consegne dei webhook hanno una coda loro, `webhooks`: la smaltisce lo scheduler, un minuto alla volta, senza far aspettare email e codici di firma. Il comando del worker non cambia.

Un'email che non parte si riprova da sola dopo 1, 5 e 15 minuti. Quello che fallisce ancora resta per 7 giorni in **Amministrazione → Job falliti**, dove si rilancia a mano: non riparte più da solo la notte.

Il percorso esatto lo mostrano la pagina finale dell'installer e, se il cron si ferma per più di un giorno, l'avviso in dashboard del super admin.

**Senza cron.** Se lo scheduler non dà segni di vita da più di 5 minuti, una visita al sito al minuto recupera dopo la risposta, entro 20 secondi, le attività che sarebbero dovute partire: prima le scadenze delle prenotazioni (con l'avanzamento della lista d'attesa) e la coda email, poi le altre, ciascuna una volta sola anche se ne ha saltate diverse, infine la coda dei job (non la stampa massiva delle tessere, che ha una coda sua lasciata al cron: senza cron la stampa oltre le 500 tessere viene rifiutata). I comandi girano nello stesso processo PHP, quindi funziona anche dove `exec` e `proc_open` sono disabilitati. Serve però PHP-FPM o LiteSpeed, che chiudono la risposta prima del lavoro: con Apache mod_php o CGI il visitatore aspetterebbe fino alla fine, quindi lì il recupero dal web resta spento e serve il cron. Restano fuori il backup (`backup:run`, troppo lungo per una richiesta web) e i battiti di `/health`, che così continua a segnalare che il cron manca. Le attività partono solo quando qualcuno apre il sito, quindi in ritardo nelle ore senza visite: per questo il cron resta consigliato.

### Comandi utili

```bash
php artisan app:installa             # tabelle, prima associazione e super admin senza passare da /install
php artisan app:disinstalla          # backup, poi svuota database e file caricati e riapre l'installer
php artisan admin:recupera-accesso   # recupero dell'accesso di un amministratore
php artisan admin:recupera-accesso <email> --riattiva   # riattiva un super admin disattivato
php artisan admin:recupera-accesso <email> --azzera-2fa   # telefono e codici di recupero persi (o «Azzera doppio fattore» dal pannello)
php artisan admin:recupera-accesso --disattiva-solo-sso   # riaccende la password se il provider SSO non funziona
php artisan installer:genera-schema  # rigenera database/installer/schema.sql dopo una migration
php artisan app:allinea-schema       # aggiunge tabelle e colonne mancanti rispetto allo schema della versione
php artisan app:comuni-aggiorna --sorgente=/percorso/Elenco-comuni-italiani.csv --geonames=/percorso/IT.txt  # rigenera il dataset dei comuni da ISTAT e GeoNames
```

---

## Aggiornamenti

Il **super admin** trova in `/aggiornamenti` la versione installata e l'ultima release GitHub, i requisiti per aggiornare (PHP, zip, cartelle scrivibili, spazio libero, prova di scrittura reale), il pulsante di aggiornamento, il caricamento di un pacchetto per i server che non raggiungono GitHub, lo storico e il collegamento alla pagina «Backup», da cui si scaricano le copie.

L'aggiornamento, sul modello dell'updater di Pinakes: lock esclusivo, backup del database (spatie/laravel-backup, altrimenti dump in PHP puro se manca `mysqldump`), download del pacchetto della release verificato con il **digest sha256 dell'API GitHub** (fail-closed), estrazione con controllo anti zip-slip, prova a secco dei permessi prima di toccare un byte, manutenzione, backup dei file, copia preservando `.env`, `storage/` e upload, pulizia dei file orfani, svuotamento di OPcache, `migrate`, allineamento dello schema, permessi, template email e pulizia cache in un processo separato, riavvio della coda. Se qualcosa fallisce dopo la copia i file tornano com'erano; se anche il ripristino fallisce il sito resta in manutenzione con il percorso del backup nel messaggio. Un pacchetto più vecchio di quello installato viene rifiutato.

Da terminale, come proprietario dei file (utile dove PHP del web server non può scrivere l'app):

```bash
php artisan app:aggiorna
```

```bash
php artisan app:aggiorna --pacchetto=/percorso/gestionale-associazioni-vX.Y.Z.zip
```

Dettagli in [docs/AGGIORNAMENTI.md](docs/AGGIORNAMENTI.md); le novità di ogni versione sono nel [CHANGELOG](CHANGELOG.md).

### Aggiornare alla 0.26.0

Nessuna migration e nessuna variabile da cambiare. Con Docker basta cambiare `VERSIONE` in `v0.26.0`. Dopo l'aggiornamento:

- **mandati SEPA, volontari, infortuni e deleghe**: se nel modulo il numero di socio era rimasto vuoto, il gestionale poteva averne scritto uno a caso. Controlla che le persone collegate siano quelle giuste, a cominciare dai mandati;
- **chi ha scelto «Ricordami» sul sito pubblico** prima dell'aggiornamento resta collegato fino a 400 giorni. Per farli rientrare tutti usa «Revoca tutti gli accessi», oppure metti a 0 la durata in *Impostazioni di sistema*;
- **il tesoriere può confermare il pagamento di chi si iscrive**. Se non vuoi, togli alla carica «Incasso allo sportello delle pre-iscrizioni» in *Ruoli e permessi*;
- **le ore cambiano**: pagine, PDF e CSV mostrano l'ora italiana, una o due ore avanti rispetto a prima. Le API danno ancora gli istanti in UTC, con il fuso scritto, tranne due campi senza fuso che diventano italiani: `data_conferma` dei partecipanti a un evento e il giorno `pagata_at` delle donazioni;
- **un plugin che si dichiara solo per la 0.25** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.26.

Se arrivi da una versione precedente alla 0.25.1, leggi prima le [note delle versioni in mezzo](docs/NOTE-DI-AGGIORNAMENTO.md).

L'elenco completo è nel [CHANGELOG](CHANGELOG.md).

### Se arrivi da una versione più vecchia

Leggi anche le note delle versioni in mezzo, in [docs/NOTE-DI-AGGIORNAMENTO.md](docs/NOTE-DI-AGGIORNAMENTO.md): dicono che cosa controllare dopo ognuna. L'aggiornamento si fa comunque in una volta sola.

---

## Architettura

| Aspetto | Implementazione |
|---|---|
| **Multi-tenancy** | Trait `BelongsToAssociazione` → global scope su `associazione_id`; middleware `tenant`; il super admin opera sull'associazione selezionata; perimetro per sede con scope dedicato |
| **Chiavi** | UUID (`HasUuids`) su tutte le entità di dominio |
| **Autenticazione** | Fortify + 2FA per gli amministratori (`utenti`), con Google o un provider OpenID Connect se configurati; guard `socio` per l'area soci; guard `account` per il frontend pubblico; Sanctum e chiavi API per le API |
| **Autorizzazione** | Policy + permessi per modulo e azione (spatie/permission) con ruoli di piattaforma (`super_admin`, `admin_associazione`, `operatore`) e ruoli dell'associazione |
| **Audit** | spatie/activitylog sui modelli, registro degli accessi, registro delle modifiche |
| **Frontend pubblico** | Per associazione su `/a/{slug}`, risolto da `RisolviTenantPubblico` senza sessione admin; moduli pubblici configurabili |
| **Pagamenti** | Interfaccia `Pagabile` (quote, prenotazioni, donazioni) con webhook per gateway |
| **Installer** | `EnsureInstalled` (prepend al gruppo web) + `InstallerService`: schema SQL iniettato via PDO, lock, marcatore del wizard legato al browser |
| **Updater** | `UpdateService`: release GitHub, digest, preflight, backup, copia, orfani, rollback; `DumpDatabasePhp` come backup senza `mysqldump` |
| **Plugin** | Cartelle in `plugins/`, provate prima di accenderle; `AmbitiPlugin` decide in quali associazioni valgono per pagine, voci, file e permessi; vedi [docs/PLUGIN.md](docs/PLUGIN.md) |
| **Code & scheduler** | Driver `database`; scheduler in `routes/console.php` monitorato (schedule-monitor) |

Convenzioni: rotte per modulo in `routes/modules/`, controller in `app/Http/Controllers/<Modulo>/`, validazione con Form Request, viste sul design system condiviso (Bootstrap 5.3, tema chiaro/scuro). Specifiche dei moduli in [docs/specs](docs/specs).

A colpo d'occhio: **229 modelli**, **oltre 350 controller**, **circa 1.600 rotte**, **oltre 240 migration**, **oltre 60 comandi artisan**, **oltre 5.600 test PHPUnit**, **oltre 200 test E2E**.

### Stack e librerie

**Laravel 13 · PHP 8.4–8.5 · MySQL 8** (test su SQLite in memoria). Fortify, Sanctum, Scout, spatie (permission, activitylog, backup, medialibrary, query-builder, data, settings, csp, honeypot, health, schedule-monitor, personal-data-export), Formello, maatwebsite/excel, barryvdh/laravel-dompdf, chillerlan/php-qrcode, propaganistas/laravel-phone, robertogallea/laravel-codicefiscale, mews/purifier, dedoc/scramble, laravel/socialite, stripe/stripe-php, srmklive/paypal; in sviluppo larastan, shipmonk/dead-code-detector, pint, debugbar.

---

## Sviluppo e test

```bash
php artisan test            # oltre 5.600 test PHPUnit (SQLite in memoria)
npm run test:e2e            # oltre 200 test E2E Playwright (DB dedicato, server automatico)
composer analyse            # phpstan: larastan livello 5 + rilevatore di codice morto, zero errori
vendor/bin/pint             # stile del codice
```

La suite comprende **60 percorsi reali** (`tests/Feature/Percorsi`): ogni test segue passo per passo quello che succede davvero in un'associazione, con più richieste HTTP fatte da attori diversi (richiedente sul sito, admin, operatore di sede, socio, volontario, scheduler): adesione e account, tesseramento e rinnovi, struttura e permessi, eventi, comunicazione e operatività, campi personalizzati e moduli.

I test che toccano un MySQL reale (iniezione dello schema, dump PHP) si attivano con una variabile:

```bash
INSTALLER_TEST_MYSQL_DSN="mysql://utente:password@127.0.0.1:3306/gestione_installer_test" php artisan test --filter=Mysql
```

L'aggiornamento vero parte da due pacchetti: il primo viene installato su un database vuoto e aggiornato al secondo, poi il secondo si aggiorna alla patch successiva con il sito interrogato durante la manutenzione (503, mai 500):

```bash
INSTALLER_TEST_MYSQL_DSN="mysql://utente:password@127.0.0.1:3306/gestione_installer_test" UPDATE_E2E_PACCHETTO_DA=/percorso/gestionale-associazioni-v0.1.0.zip UPDATE_E2E_PACCHETTO_A=/percorso/gestionale-associazioni-v0.2.0.zip php artisan test --filter=AggiornamentoPacchettiRealiTest
```

Analisi statica: [docs/ANALISI-STATICA.md](docs/ANALISI-STATICA.md).

### Controlli automatici (CI)

Ogni pull request verso `main` (e ogni push su `main`) passa dai workflow in `.github/workflows`, sul modello di Pinakes:

| Workflow | Cosa verifica |
|---|---|
| **Qualità del codice** | `composer validate --strict` e `composer audit`, Pint, PHPStan, compilazione di viste/rotte/config, PHPUnit su PHP 8.4 e 8.5, build Vite, `npm audit`, pacchetto di release costruito e controllato come al tag |
| **Compatibilità database** | migration su database vuoto e test MySQL reali (schema dell'installer, dump PHP) su MySQL 5.7, 8.0, 8.4, 9.6 e MariaDB 10.11, 11.4; su MySQL 9.6 `schema.sql` rigenerato deve coincidere con quello committato |
| **Aggiornamento** | la v0.1.0 e quasi tutte le versioni dalla v0.4.0 alla precedente, installate una per una su MySQL 8.4 e aggiornate al pacchetto del commit, poi alla patch successiva: dati, upload e `.env` intatti, migration complete, sito in 503 durante la manutenzione |
| **E2E** | suite Playwright completa su MySQL 8.4 e Chromium, con report e tracce come artifact se fallisce |
| **Sicurezza e supply chain** | zizmor, actionlint, yamllint, ShellCheck; dependency review delle PR; gitleaks su tutta la storia (`.gitleaks.toml`); Trivy |
| **CodeQL** | JavaScript dell'applicazione e workflow GitHub Actions (PHP è coperto da PHPStan) |
| **Pullfrog** | review su richiesta (`workflow_dispatch`), in sola lettura |

Le action sono fissate per SHA e nessun checkout conserva le credenziali; i workflow settimanali (database, sicurezza, CodeQL) girano anche senza commit, perché cambiano le immagini e le CVE.

---

## Pubblicare una versione

1. Se ci sono migration nuove: `php artisan installer:genera-schema` (il test `SchemaSqlTest` fallisce altrimenti).
2. Sposta le note della versione precedente dal README a [docs/NOTE-DI-AGGIORNAMENTO.md](docs/NOTE-DI-AGGIORNAMENTO.md), aggiungi quelle nuove e controlla che funzioni e immagini siano ancora attuali.
3. Aggiorna `VERSION` (semver; con `-rc.N` è una prerelease, proposta solo alle installazioni con `UPDATE_CHANNEL=rc`), committa e pusha.
4. `bash bin/create-release.sh X.Y.Z`: controlla il tree, crea e pusha il tag, aspetta la GitHub Action `release.yml` (che costruisce il pacchetto con `bin/build-release.sh` su PHP 8.4 e lo carica nella release con lo SHA256) e verifica asset, checksum e digest.

Il pacchetto si può costruire anche in locale con `bash bin/build-release.sh`.

---

## Sicurezza e privacy

- Nessun dato dell'installazione nel repository: `.env` ignorato, il pacchetto di release non contiene `.env`; il wizard lo crea in produzione (`APP_DEBUG=false`).
- Il wizard non sovrascrive mai un database già installato; a schema installato lo step admin resta al browser che ha avviato l'installazione; la creazione del super admin chiude `/install` nella stessa richiesta.
- Export CSV/Excel protetti dalla formula injection, CSP, honeypot, HSTS facoltativo, blocco dei tentativi di accesso con audit per associazione, identità confermata prima di cambiare le impostazioni di sistema o caricare codice, doppio fattore che si può rendere obbligatorio per lo staff.
- Accesso degli operatori con il provider OpenID Connect dell'organizzazione o con Google, anche come unico accesso: vedi [docs/SSO.md](docs/SSO.md), con i casi di Authentik, Google Workspace e Zitadel.
- Con lo stesso provider possono entrare nell'area soci anche i soci, se l'associazione lo accende e dopo che ognuno ha collegato il suo account.
- Export dei dati personali e cancellazione dell'account (GDPR) dall'area riservata, con anonimizzazione e rimozione dei dati non ancora approvati. Accessi riusciti conservati 12 mesi, falliti 90 giorni.
- Backup del database prima di ogni aggiornamento; backup pianificati con spatie/laravel-backup, anche copiati fuori dal server: vedi [docs/BACKUP.md](docs/BACKUP.md).
- I dati più delicati (schede dei minori, infortuni, beneficiari) sono cifrati con la `APP_KEY`: conservala, senza non si leggono più.

---

## Licenza

[MIT](LICENSE).

Nel dataset dei comuni (`resources/data/comuni.json`) nomi, sigle e codici catastali vengono dall'[elenco dei comuni ISTAT](https://www.istat.it/classificazione/codici-dei-comuni-delle-province-e-delle-regioni/) (licenza CC BY 3.0 IT) e i CAP da [GeoNames](https://www.geonames.org/), licenza [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). I dati dei CAP sono forniti così come sono, senza garanzia di completezza: Poste Italiane non pubblica l'elenco ufficiale.

Font e librerie distribuiti con il gestionale hanno il proprio file di licenza accanto, in `public/assets`.
