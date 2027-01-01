# Note di aggiornamento delle versioni passate

Che cosa controllare dopo l'aggiornamento a ogni versione, dalla più recente. Le note dell'ultima sono nel [README](../README.md#aggiornamenti); le novità complete nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.25.1

Sette correzioni, senza migration e senza variabili da cambiare. Con Docker basta cambiare `VERSIONE` in `v0.25.1`. Dopo l'aggiornamento:

- **i totali delle quote possono scendere**: non contano più le quote da pagare dei soci che sono nel cestino. Non si è cancellato niente: se ripristini il socio, tornano;
- **alcuni pulsanti spariscono a chi non li poteva usare**: se a qualcuno servono, controlla la sua carica in *Ruoli e permessi*. Chi può solo consultare i soci non vede più quelli nel cestino;
- **programmi che usano le API delle quote**: per sapere se una quota è scaduta leggi il campo nuovo `stato_calcolato`; `stato` resta com'era. Creare una quota per chi non è stato ammesso ora risponde con l'errore 400 `invalid_field`.

Se arrivi da una versione precedente alla 0.25.0, leggi prima le [note delle versioni in mezzo](#aggiornare-alla-0250).

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.25.0

Nessuna migration e nessuna variabile da cambiare: chi ha già il gestionale su un hosting aggiorna come sempre, e Docker non lo riguarda. Tieni presente solo che:

- **un plugin che si dichiara solo per la 0.24** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.25;
- **chi vuole passare a Docker** segue [questa procedura](DOCKER.md#passare-da-un-hosting-a-docker-o-ripristinare-un-backup): serve un backup completo, con la stessa `APP_KEY`.

Se arrivi da una versione precedente alla 0.24.1, leggi prima le [note delle versioni in mezzo](#aggiornare-alla-0241).

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.24.1

Otto correzioni di sicurezza e privacy, senza migration e senza variabili da cambiare. Dopo l'aggiornamento:

- **eventi con un'immagine presa da un altro sito**: non si mostra più. Apri l'evento: il modulo lo segnala e chiede di caricarla;
- **annunci con immagini di altri siti**: restano solo quelle caricate nel gestionale. Il testo non cambia;
- **foto già sul sito**: l'aggiornamento toglie da solo il luogo dello scatto da loghi, gallerie pubbliche e documenti già mostrati. Chi copia i file a mano lancia `php artisan soci:rielabora-foto`, che ora fa anche questo; se una foto non si riesce a ripulire, il comando dice quale ricaricare;
- **chi legge il file JSON dei dati dell'account** con un programma trova nomi diversi: `account` è diventato `profilo`;
- **programmi che usano le API degli eventi**: `immagine_url` è vuoto se l'immagine stava su un altro sito.

Se arrivi da una versione precedente alla 0.24.0, leggi prima le [note della 0.24.0](#aggiornare-alla-0240): riguardano solleciti, pagamenti in ritardo e API.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.24.0

È una versione funzionale, con 2 migration che non toccano i dati esistenti e nessuna variabile di configurazione nuova. Prima di aggiornare, tieni presente che:

- **solleciti**: l'elenco ora contiene anche corsi, carnet, centri estivi e altre quote. Prima di un invio in blocco scegli la categoria, se vuoi sollecitare solo la quota associativa;
- **pagamento arrivato dopo la scadenza di una prenotazione**: se i posti non ci sono più, la prenotazione resta scaduta e l'incasso va in «Da verificare». Guarda quell'elenco: lì decidi se rimborsare o tenere il credito;
- **corsi e spazi già pagati**: non si liberano più da soli, nemmeno se la banca restituisce l'addebito. Arriva un avviso e la decisione è della segreteria;
- **programmi che usano le API**: una prenotazione fatta dalla segreteria per chi non ha un account ha `email` vuota; il socio è in `socio_id`. Con `non_duplicare` la richiesta di una quota può rispondere con una quota annullata, che ha `stato` «Annullata»: non se ne crea un'altra;
- **un plugin che si dichiara solo per la 0.23** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.24.

Se arrivi da una versione precedente alla 0.23.0, leggi prima le note della 0.23.0: riguardano le chiavi API con «Accesso totale», le passkey e i bonifici.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.23.0

È una versione funzionale, con 12 migration che aggiungono solo tabelle e colonne; l'unica variabile di configurazione nuova è facoltativa. Prima di aggiornare, tieni presente che:

- **chiavi API con «Accesso totale» (`*`)**: possono usare da subito anche i nuovi indirizzi, cioè leggere verbali e copie archiviate, compreso il libro soci, leggere gli annunci non ancora pubblicati, importare e abbinare l'estratto conto e registrare donazioni. Rivedile in «API» e lascia solo ciò che serve. Le altre chiavi fanno quello che facevano prima;
- **nascono spenti** passkey, contatto di emergenza, scheda dell'uscita, turni riservati al registro dei volontari, segnalazioni e pubblicazione dei risultati dei progetti;
- **passkey**: funzionano solo in HTTPS e sull'indirizzo di `APP_URL`. Se i soci aprono il sito da un altro indirizzo scrivilo in `PASSKEY_URL` prima di accenderle: cambiandolo dopo, quelle già aggiunte non valgono più;
- **bonifici**: chiedi alla banca se accetta il file `pain.001.001.09` o `pain.001.001.03` e sceglilo in fondo a *Bonifici in uscita*. Il formato CBI, che alcune banche italiane chiedono ancora, non c'è: la richiesta resta aperta nella #407. Fai la prima prova con un importo piccolo;
- **IBAN dei volontari**: è un dato personale. In *Conservazione dei dati* puoi scegliere dopo quanto tempo dal pagamento si cancella;
- **bilancio sociale**: rigenerando i dati di un anno, i progetti in bozza non compaiono più;
- **PDF delle pratiche RUNTS**: sono in PDF/A-3b, ma non passano da un validatore. Se il portale ne rifiuta uno, controllalo con veraPDF, che è gratuito;
- **un plugin che si dichiara solo per la 0.22** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.23.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.22.1

È una versione di correzioni: nessuna migration e nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **calendario pubblico**: chi si era abbonato dal proprio telefono non vede più gli eventi riservati ai soci. Il calendario personale dell'area soci ha solo quelli a cui la persona partecipa o che ha prenotato;
- **informativa privacy**: se ne hai scritta una tua, aggiungi che login e logout si conservano 12 mesi e gli accessi falliti 90 giorni. Quella predefinita lo dice già. Gli accessi più vecchi si cancellano da soli la notte dopo l'aggiornamento;
- **check-in dall'API**: un programma esterno ora riceve un rifiuto per chi ha solo tessere scadute o annullate: `tessera_non_valida` se la chiave può leggere i soci (`soci:read`), altrimenti `checkin_non_consentito`;
- **email non riuscite**: non ripartono più ogni notte. Dopo quattro tentativi restano per 7 giorni in *Amministrazione → Job falliti*, da cui il super admin le rilancia a mano;
- **webhook**: la coda nuova la svuota lo scheduler, quindi non c'è niente da cambiare. Se hai un worker sempre acceso, continua con lo stesso comando;
- **cookie di sessione**: se `APP_URL` è in `https://` ma il sito si apre anche in `http://`, da lì non si entra più. Per tornare come prima scrivi `SESSION_SECURE_COOKIE=false` nel `.env`.

Se arrivi da una versione precedente alla 0.22.0, leggi prima le note della 0.22.0: riguardano le chiavi API con «Accesso totale» e l'elenco dei soci.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.22.0

È una versione funzionale, con 4 migration che aggiungono solo tabelle e colonne; le variabili di configurazione nuove sono tutte facoltative. Prima di aggiornare, tieni presente che:

- **chiavi API con «Accesso totale» (`*`)**: possono usare da subito anche i nuovi indirizzi, cioè leggere le conversazioni dei soci con la segreteria e gli appuntamenti, rispondere ai soci, scaricare i documenti del protocollo e le ricevute delle donazioni, creare quote e registrarne il pagamento. Rivedile in «API» e lascia solo ciò che serve. Le altre chiavi fanno quello che facevano prima;
- **elenco soci**: si apre con tutti, anche chi non ha una tessera valida, e così l'esportazione senza filtri. Per vedere solo le tessere valide scegli «Stato tessera: Attive» nei filtri; un filtro già salvato resta com'è;
- **super admin**: per le impostazioni di sistema, i pacchetti caricati a mano, i plugin e gli altri super admin si chiede di nuovo la password, e il codice se lo usi. Chi entra solo con Google deve prima attivare la verifica in due passaggi;
- **nascono spenti** promemoria del protocollo, ricevuta automatica delle donazioni, immagine su Telegram, HSTS e filtro sui gruppi dell'SSO;
- **ricevute delle donazioni**: usano la stessa numerazione di quote e prenotazioni. Prima di accenderle chiedi al consulente se ti va bene;
- **un plugin che si dichiara solo per la 0.21** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.22.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.21.1

Corregge l'unione di due schede dello stesso socio, senza migration né nuove variabili di configurazione.

- **Se hai già unito delle schede**, turni, cariche, presenze alle riunioni, note e consensi della scheda doppia sono rimasti lì, nel cestino. Per recuperarli ripristina quella scheda da *Soci → Cestino* e uniscila di nuovo da «Possibili duplicati». Fallo presto: il cestino si svuota da solo dopo 90 giorni, e ciò che era su una scheda già eliminata non si recupera.
- **Leggi l'avviso dopo ogni unione**: dice che cosa non è potuto passare, per esempio una cessazione se il socio principale è ancora iscritto, o un tutore revocato su una delle due schede.

## Aggiornare alla 0.21.0

È una versione funzionale, con 4 migration che aggiungono solo tabelle e colonne; nessuna variabile di configurazione nuova. Prima di aggiornare, tieni presente che:

- **email nella lingua del socio**: se tra le lingue del sito ne hai scelte altre oltre all'italiano, chi si iscrive in quella lingua riceve così anche le email automatiche. I modelli che hai modificato restano in italiano finché non ne scrivi la traduzione, nella pagina dei modelli;
- **prestiti, appuntamenti e passaggi in auto** nascono spenti: si accendono dalle loro pagine quando servono;
- **un plugin che si dichiara solo per la 0.20** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.21.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.20.0

È una versione funzionale, con 10 migration che aggiungono tabelle e colonne o convertono i permessi delle chiavi API; variabili di configurazione nuove, tutte facoltative. Prima di aggiornare, tieni presente che:

- **chiavi API con «Accesso totale» (`*`)**: possono usare da subito anche i nuovi indirizzi, cioè donazioni, prenotazioni, risposte ai moduli, note, attività, protocollo e PDF di tessere e ricevute. Dopo l'aggiornamento rivedile in «API» e lascia solo ciò che serve. Le altre chiavi si convertono da sole e fanno quello che facevano prima;
- **assemblee**: di quelle ancora da tenere i soci convocati leggono anche le descrizioni dei punti all'ordine del giorno. Controlla che non ci siano appunti interni;
- **«Scrivi agli iscritti»** manda avvisi di servizio: li riceve anche chi ha rifiutato le comunicazioni. Non usarlo per le promozioni;
- **richieste dei soci, soci che non si vedono e raccolte sul sito** nascono spenti. Chi può vedere e risponde alle richieste si sceglie nei ruoli: all'inizio il permesso ce l'ha chi già cura i soci;
- **tessere in scadenza**: i numeri possono cambiare, perché ora contano solo i soci attivi che non hanno ancora rinnovato, con i giorni di preavviso scelti dall'associazione;
- **dietro un reverse proxy** (Docker, Nginx, Traefik, un tunnel) scrivi `TRUSTED_PROXIES` nel file `.env`: [come fare](INSTALLER.md#dietro-un-reverse-proxy);
- **un plugin che si dichiara solo per la 0.19** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.20.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.19.0

È una versione funzionale, con 8 migration che aggiungono solo tabelle e colonne; le variabili di configurazione nuove riguardano solo l'SSO e sono facoltative. Corregge anche il passaggio ai pagamenti online, che in Chrome poteva bloccarsi, e aggiorna librerie con segnalazioni di sicurezza: conviene non rimandarla. Prima di aggiornare, tieni presente che:

- **le novità nascono spente o uguali a prima**: chilometri ai volontari, canale Telegram, dati dei partecipanti, pagine nel sito e SSO si accendono solo se li configuri, e la scadenza delle quote resta quella di oggi finché non ne scegli un'altra;
- **estratto conto**: se hai più conti, importando un CSV o un Excel ora devi scegliere su quale; gli XML CAMT.053 si riconoscono dall'IBAN. Le righe già importate restano senza conto finché non reimporti lo stesso periodo: allora passano al conto scelto, con i movimenti già abbinati. Controlla quindi di scegliere quello giusto;
- **rimborsi ai volontari già pagati**: la loro nota spese in PDF entra nell'archivio dei giustificativi dopo averla scaricata una volta. Prima di usare i chilometri fai verificare delibera e tariffa al consulente;
- **«Solo SSO»** toglie la password a tutto il pannello: accendilo solo dopo aver provato il provider. Se poi smette di funzionare, dal server: `php artisan admin:recupera-accesso --disattiva-solo-sso`;
- **un plugin che si dichiara solo per la 0.18** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.19.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.18.0

È una versione funzionale, con 2 migration che aggiungono solo tabelle; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **un plugin già acceso vale in tutte le associazioni, come prima**: per limitarlo, apri «Plugin» e scegli «Solo alcune»;
- **un plugin che si dichiara solo per la 0.17** (`gestionale_fino`) dopo l'aggiornamento resta fermo, con il motivo nella pagina: serve una sua versione che dichiari anche la 0.18;
- **dove un plugin non vale** spariscono voci, pulsanti e permessi e le sue pagine non si aprono, anche per il super admin; i dati restano. La scelta decide chi lo usa, non che cosa può leggere il suo codice;
- **chi ha una sola associazione** non vede niente di nuovo.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.17.0

È una versione funzionale, con una migration che aggiunge solo colonne; una variabile di configurazione nuova, facoltativa (`PLUGIN_ATTIVI`). Prima di aggiornare, tieni presente che:

- **nessun plugin è incluso né acceso**: chi non ne installa non vede differenze. Un plugin è codice e legge i dati di tutte le associazioni: accendi solo quelli di chi conosci e fai prima un backup;
- **dopo ogni aggiornamento i plugin si riprovano**: chi non è compatibile con la versione nuova resta spento, con il motivo nella pagina «Plugin»;
- **anno della quota nelle ammissioni**: se la delibera cade in un anno sociale diverso da quello in corso, la pagina avvisa e chiede per quale anno creare quota e tessera. In partenza è l'anno in corso, come prima;
- **un nuovo comando nello scheduler**, `plugin:verifica`: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.16.0

È una versione funzionale, con 2 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **l'anno sociale non cambia da solo**: chi non lo sceglie in Configurazioni → Tesseramento non vede differenze. Se cambi la data ad anno iniziato, la pagina ti chiede per che anno valgono le tessere già emesse: finché non scegli, quei soci non si possono rinnovare. Se scegli l'anno prima, si spostano anche gli anni precedenti di chi è socio da più tempo, e con loro le statistiche e i totali per anno. Fai prima un backup;
- **le domande su carta** entrano nella seduta di ammissione dopo che ne scrivi la data in «Richieste iscrizione». Chi non ha un'email va avvisato a mano dell'esito;
- **chi è respinto si può conservare come «Non ammesso»**: controlla il tempo in Registri privacy → Conservazione (12 mesi in partenza). Nessuna scheda si cancella da sola;
- **il registro modifiche mostra molto di più**, a ognuno solo le aree e le sedi che già vede. Cambi di cariche, esportazioni e invii si registrano da questa versione in poi. Le attività si conservano 365 giorni, come prima: la durata si cambia in fondo alla pagina;
- **la dettatura vocale è spenta**. Funziona solo su computer, con Chrome dalla 139 o Firefox dalla 160, e scarica il riconoscimento della lingua sul dispositivo. È stata provata con un riconoscimento simulato, non con un microfono vero: provala prima di proporla agli altri;
- **nessun comando nuovo nello scheduler**: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.15.0

È una versione funzionale, con 7 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **controlla la pagina Backup** dopo l'aggiornamento: dove manca `mysqldump` il backup della notte falliva, ora lo fa il gestionale. Prova un ripristino almeno una volta;
- **la copia fuori dal server** parte solo con la password degli archivi: conservala altrove, senza non si aprono. Meglio SFTP o S3: con FTP cifrato PHP non controlla il certificato del server. Il collegamento a server veri non è stato provato: dopo averla accesa controlla che la prima copia sia arrivata;
- **il doppio fattore per lo staff è spento**. Se lo chiedi, ognuno ha 14 giorni per attivarlo e poi non entra finché non lo fa;
- **grigi, link e pulsanti sono un po' più scuri** per tutti, per leggersi meglio; il colore scelto dall'associazione non cambia;
- **per scaricare un backup** servono ora password e codice di verifica, e dalla pagina Aggiornamenti non si scarica più;
- **un bene «fuori uso» non si presta più**: ricontrolla lo stato dell'inventario;
- **le azioni esterne** mandano dati a servizi che scegli tu: aggiungili al registro dei trattamenti;
- **nuovi comandi nello scheduler** (`backup:richiesto`, `backup:copia-fuori` e i promemoria dei controlli): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.14.0

È una versione funzionale, con 7 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **quasi tutto è spento**: sostituzioni dei turni, consultazione dei libri e dimissioni online si accendono dalle loro pagine; le posizioni da volontario vanno sul sito una per una;
- **le regole vengono dal tuo statuto**: scrivi tu il testo e i termini delle dimissioni e della consultazione dei libri, e fai rileggere informativa e regolamenti a chi segue la privacy;
- **la firma con codice** è una firma elettronica semplice: per i verbali da depositare chiedi al notaio o al consulente se basta;
- **prima di mostrare un verbale ai soci** rileggilo: vedranno anche i nomi scritti nel testo. Gli allegati restano riservati;
- **la presa visione non è un consenso**: serve a dimostrare che un testo è stato letto e non blocca niente;
- **un nuovo comando nello scheduler**, `prese-visione:promemoria`: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.13.0

È una versione funzionale, con 8 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **i rimborsi online sono spenti** e provati solo con risposte simulate di Stripe, PayPal e Satispay: prima di usarli fai una prova con pochi euro. Quando sono accesi li può mandare chi ha il permesso di scrivere in economia; si rimborsa solo l'importo intero;
- **l'annullo di un evento è definitivo**: le prenotazioni si annullano e chi frequenta viene avvisato, ma i volontari dei turni vanno avvisati a mano;
- **«Revisore o consulente»** è una carica nuova di sola lettura. I ruoli personalizzati vanno ricontrollati; per un accesso a tempo c'è la data di fine in Ruoli e permessi;
- **un pagamento per più quote** vale per le quote con un link di pagamento ancora valido;
- **i movimenti ricorrenti** aspettano una conferma, salvo quelli che scegli di registrare da soli; la previsione di cassa è una stima;
- **i modelli di esportazione** non garantiscono il tracciato di un ente: confronta il file con le sue istruzioni;
- **tre nuovi comandi nello scheduler** (`accessi:avvisa-scadenza`, `movimenti:ricorrenti`, `rimborsi:controlla`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.12.0

È una versione funzionale, con 10 migration che aggiungono solo tabelle e colonne; tre variabili di configurazione nuove, tutte facoltative. Prima di aggiornare, tieni presente che:

- **correzione importante per chi incassa online**: nelle versioni precedenti il gestionale rifiutava le notifiche di Stripe e PayPal. Dopo l'aggiornamento apri il pannello di Stripe, cerca le notifiche (webhook) non riuscite e rimandale: le quote, le prenotazioni e le donazioni già pagate si registrano. Con PayPal l'incasso non partiva: controlla gli ordini rimasti approvati e non incassati;
- **ora di annunci ed eventi**: il gestionale leggeva come UTC le ore scritte a mano. Ora annunci e iscrizioni si aprono e si chiudono all'ora italiana scritta, e i calendari mostrano l'ora giusta. Se usi Google Calendar, premi «Sincronizza gli eventi futuri» in Configurazioni → Google Calendar: quelli già inviati restano altrimenti con l'ora sbagliata;
- **i controlli fiscali sono segnali, non un verdetto**: scegli regime fiscale e natura delle categorie di entrata e porta i numeri al consulente. Cambiare la natura di una categoria vale anche per i movimenti già scritti;
- **quasi tutto è spento**: accesso con Google, riepilogo settimanale, accettazione dello Statuto e tessera disegnata si accendono dalle loro pagine. Nessuna email in più parte da sola;
- **nell'iscrizione online senza account** la prima email contiene i link ai documenti; gli allegati PDF arrivano dopo la conferma dell'indirizzo;
- **l'accesso con Google** ha bisogno di credenziali create nella console di Google. Si scrivono in Impostazioni di sistema, che compila da sola le tre variabili facoltative `GOOGLE_LOGIN_*`. Chi lascia l'incarico va disattivato anche nel gestionale;
- **prima di stampare molte tessere disegnate** provane una e controlla QR, fronte e retro;
- **tre nuovi comandi nello scheduler** (`comunicazioni:invia-programmate`, `email:controlla-domini`, `riepilogo:settimanale`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.11.1

Contiene soprattutto correzioni, senza migration né nuove variabili di configurazione.

- **Assemblee con quota richiesta**: chi aveva pagato in contanti, con bonifico o con addebito SEPA restava fuori dall'elenco degli aventi diritto. Dopo l'aggiornamento, apri le assemblee non ancora tenute e aggiorna l'elenco.
- **Ruoli personalizzati**: chi vede i soci ma non ha il permesso di vedere le quote non trova più importi e pagamenti nella scheda del socio. Se gli servono, dagli il permesso sulle quote.
- **API**: `stato` segue la data di pagamento. I valori restano `Pagata` e `Da Pagare`, ma quote già pagate a mano che risultavano da pagare ora risultano pagate.

## Aggiornare alla 0.11.0

È una versione funzionale, con 2 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **l'esportazione completa contiene tutti i dati**: la chiedono solo l'amministratore e il presidente, con password e codice di verifica, e il file si scarica per 24 ore. Conservalo in un posto sicuro;
- **esportazione e importazione passano dalla coda `stampa`**: servono il cron vero e, con un worker, `--queue=default,stampa`;
- **l'importazione è del super admin** e vuole la stessa versione nelle due installazioni. Fai prima un backup; password e chiavi dei servizi esterni si scelgono di nuovo;
- **i beneficiari sono spenti**: prima di accenderli senti chi segue la privacy. Si parte dal solo codice e dal solo amministratore; per gli altri ci sono le cariche «Referente dei beneficiari» e «Addetto ai servizi»;
- **un nuovo comando nello scheduler**, `esportazioni:pulisci` ogni ora: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.10.0

È una versione funzionale, con 7 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **i testi pronti sono bozze**: delibere, comunicazioni e regolamenti delle lotterie vanno riletti con lo statuto, il Comune o il consulente;
- **infortuni e controlli riservati** li vede all'inizio solo l'amministratore. Per gli altri ci sono le cariche «Referente degli infortuni» e «Referente dei controlli»; i ruoli personalizzati vanno ricontrollati. I dati degli infortuni sono cifrati con la `APP_KEY` e si cancellano dieci anni dopo la chiusura; gli allegati restano sul disco privato, non cifrati;
- **la conservazione dei dati non cancella nulla da sola**: si scelgono i mesi, una volta al mese arriva un avviso e una persona conferma l'elenco. Chi è cessato senza una data registrata resta fuori finché non la scrivi in Cessazioni. Fai prima un backup;
- **le risposte ai moduli online** si cancellano dopo 365 giorni, o dopo il tempo scelto per ogni modulo;
- **le email verso indirizzi inesistenti** si fermano da sole dopo gli errori del server di posta; le convocazioni di assemblea partono comunque;
- **quattro nuovi comandi nello scheduler** (`abilitazioni:promemoria`, `infortuni:cancella-vecchi`, `moduli:cancella-risposte`, `privacy:controlla-conservazione`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.9.0

È una versione funzionale, con 5 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **tutto è spento**: corsi senza modalità sportiva, area dell'istruttore, iscrizioni online, prenotazione degli spazi e scheda dei minori si accendono uno per uno;
- **la scheda dei minori contiene dati sulla salute**: prima di accenderla senti chi segue la privacy e ricontrolla le tutele registrate. Un istruttore la apre solo se lo autorizzi dalla sua scheda. I dati sono cifrati con la `APP_KEY`: se la perdi non si leggono più;
- **un permesso nuovo**: «Schede riservate dei minori» all'inizio è solo dell'amministratore e si affida con la carica «Referente dei minori». Il modulo di permessi degli istruttori si chiama ora «Istruttori, docenti e compensi». I ruoli personalizzati vanno ricontrollati;
- **per gli spazi a pagamento** la natura fiscale dell'incasso va decisa con il consulente; i rimborsi sono manuali;
- **quattro nuovi comandi nello scheduler** (`corsi:libera-posti`, `spazi:prenotazioni`, `minori:cancella-schede`, `convocazioni:promemoria`): con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.8.0

È una versione funzionale, con 8 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **quasi tutto è spento**: bonifico con QR, riduzioni, decadenza per morosità, commissioni dei pagamenti online e acconto si attivano dalle loro pagine. Senza regole gli importi non cambiano;
- **la decadenza per morosità segue lo statuto**: scrivi le sue regole prima di accenderla; il gestionale prepara preavviso e bozza, decide l'organo competente;
- **le commissioni online** si contano dalla data che scegli. Quella di Satispay si ricava dall'importo accreditato;
- **con l'acconto** il biglietto arriva dopo il saldo, i rimborsi sono manuali e nessuna prenotazione si annulla da sola. Per gite con pernottamento chiedi quali regole valgono;
- **l'esercizio non solare** va concordato con il consulente: compensi sportivi, donazioni, cinque per mille e IVA restano per anno solare, e con un esercizio chiuso il mese non si cambia più;
- **un nuovo comando nello scheduler**, `pagamenti:commissioni` ogni ora: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.7.0

È una versione funzionale, con 9 migration che aggiungono tabelle e colonne e rendono facoltativa l'email dei soci; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **soglie di legge ed elenchi per la Trasparenza vanno riletti con il consulente**: il gestionale fa i conti con i dati che trova e indica la norma, non dà un parere. Niente va sul sito senza la tua conferma;
- **un anno chiuso non si modifica più**: movimenti, giustificativi e saldi restano fermi finché l'amministratore o il presidente non lo riapre scrivendo il motivo;
- **i movimenti già registrati si assegnano ai conti a mano**, un metodo di pagamento alla volta, da Economia → Conti e casse;
- **l'accesso con un link via email è spento**: si attiva in Configurazioni → Accesso dei soci. Chi usa la stessa casella di un altro socio può entrare al suo posto;
- **un nuovo comando nello scheduler**, `iscrizioni:promemoria` alle 8:20: con il cron di `schedule:run` già attivo non c'è niente da configurare.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.6.1

Aggiornamento di sicurezza, senza migration: cambiare o reimpostare la password dello staff chiude ora tutti gli altri accessi aperti, anche con le sessioni su file. Chi ha cambiato la password dal suo ultimo accesso dovrà accedere di nuovo. Dettagli nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.6.0

È una versione funzionale, con 14 migration che aggiungono solo tabelle e colonne; nessuna nuova variabile di configurazione. Prima di aggiornare, tieni presente che:

- **i dati fiscali vanno fatti verificare al consulente** prima dell'uso reale: regime, bollo e ritenute delle fatture elettroniche, voci del rendiconto per cassa, file per il 730 precompilato (da controllare anche con il software dell'Agenzia delle entrate);
- **le fatture si inviano a mano**: il gestionale scarica il file XML, da caricare sul portale «Fatture e corrispettivi»;
- **alcune funzioni richiedono un contratto o un account dell'associazione**: addebiti SEPA (contratto SDD e codice creditore), Satispay Business, wallet Apple e Google, SMS con Twilio. Finché non si configurano restano spente;
- **le donazioni ricorrenti** funzionano solo con Stripe e nascono spente: prima si aggiungono al webhook gli eventi `invoice.paid` e `customer.subscription.deleted`, poi si attivano in Impostazioni pagamenti;
- **un nuovo comando nello scheduler**, `satispay:ricontrolla` ogni dieci minuti: con il cron di `schedule:run` già attivo non c'è niente da configurare;
- **i ruoli personalizzati vanno ricontrollati**: l'aggiornamento esegue da solo `migrate` e `app:aggiorna-permessi`, che porta i permessi dei moduli nuovi.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.5.3

Due migration, eseguite dall'aggiornamento, aggiungono una tabella e una colonna; nessuna nuova variabile di configurazione. Un account verificato può ora seguire i soci minorenni di cui è tutore: la segreteria registra il rapporto da Account frontend → Gestisci tutele. La nota per la detrazione sportiva non compare più sulle ricevute pagate in contanti, qualunque cosa dicano le impostazioni salvate; quelle già emesse restano come sono. Eliminare un'associazione non disattiva più il super admin collegato: chi è già rimasto chiuso fuori rientra con `php artisan admin:recupera-accesso <email> --riattiva`. Corregge anche un avviso di sicurezza su league/commonmark. Dettagli nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.5.2

Nessuna modifica all'applicazione e nessuna migration: corregge solo lo script con cui si pubblicano le release. Chi è sulla 0.5.1 può aggiornare o restare dov'è. Dettagli nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.5.1

Aggiornamento di sicurezza, senza migration: porta Laravel Fortify alla 1.45 per due avvisi sul login. Le versioni 0.5.1 e 0.5.2 possono stampare la nota per la detrazione sportiva anche sui pagamenti in contanti. Per queste versioni, escludi i contanti in Configurazioni → Ricevute e fisco. Dettagli nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.5.0

Porta la modalità ASD/SSD (issue #83), con 32 migration che aggiungono solo colonne e tabelle. Prima di aggiornare, tieni presente che:

- **la modalità nasce spenta per tutte le associazioni**: finché resta spenta, menu, check-in, quote, ricevute, prima nota, report e dashboard si comportano come prima;
- **l'aggiornamento esegue da solo** `migrate` e `app:aggiorna-permessi`, che porta i nuovi moduli di permessi "Corsi, abbonamenti e carnet" e "Istruttori e compensi"; i ruoli personalizzati vanno ricontrollati;
- **due nuove attività nello scheduler**, `carnet:aggiorna-stati` alle 6:30 e i promemoria dei certificati medici in quella delle 7:45: con il cron di `schedule:run` già attivo non c'è niente da configurare;
- **i moduli pubblici con il certificato medico** richiedono un limite di upload di PHP di almeno 10 MB;
- **valori fiscali e soglie da far verificare al consulente**, se si accende la modalità: età e testo della nota per la detrazione, codici di esenzione e IVA detraibile delle categorie commerciali, soglie dei compensi degli istruttori e numerazione delle ricevute con la stagione sportiva.

I dettagli per chi aggiorna sono in [AGGIORNAMENTI.md](AGGIORNAMENTI.md); l'elenco completo è nel [CHANGELOG](../CHANGELOG.md).

## Aggiornare alla 0.4.0

È una versione funzionale, con 22 migration. Prima di aggiornare, tieni presente che:

- **l'aggiornamento esegue da solo** `migrate`, `app:allinea-schema`, `app:aggiorna-permessi`, `app:sincronizza-template-email` e `soci:rielabora-foto`; chi aggiorna a mano li lancia nello stesso ordine;
- **la pagina dello scanner non è più aperta a tutti**: servono i nuovi permessi di check-in o quelli sugli eventi o sulle tessere, e il Volontario non la vede più; arrivano il ruolo **Addetto check-in** e il modulo **Presenze in sede**, e i ruoli personalizzati vanno ricontrollati;
- **le foto dei soci vengono rielaborate** (ritaglio 4:5, niente EXIF e GPS) e l'estensione PHP `exif` entra tra i requisiti;
- **`public/robots.txt` ora lo genera l'applicazione** con la sitemap: l'aggiornamento cancella il vecchio file solo se non l'avevi personalizzato, altrimenti va tolto a mano;
- **il cron resta consigliato**: senza, le attività partono dalle visite al sito solo con PHP-FPM o LiteSpeed; la stampa massiva oltre le 500 tessere passa dalla coda `stampa`, quindi cron e worker vanno lanciati con `--queue=default,stampa`, e un `DB_QUEUE_RETRY_AFTER` fissato nel `.env` va portato almeno a 360;
- **log email, accessi falliti e presenze in sede hanno una durata massima**, applicata ogni notte;
- **la ricerca per CAP** usa i CAP di GeoNames inclusi nel dataset; CAP propri si aggiungono con `php artisan app:comuni-aggiorna --cap=/percorso/cap.csv`, da rilanciare dopo ogni aggiornamento. Chi rigenera il dataset da ISTAT e GeoNames aggiunge anche `--cap` per non perdere i propri CAP.

L'elenco completo è nel [CHANGELOG](../CHANGELOG.md).
