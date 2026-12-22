# Tutela dei soci minorenni

Il tutore usa un account del mini-sito con email verificata. Può usare lo stesso account per il proprio profilo socio e per accedere alle tutele registrate dalla segreteria. La segreteria apre **Account frontend → Gestisci tutele**, seleziona un minore della stessa associazione, imposta la validità e conferma di aver verificato il rapporto. La verifica del rapporto avviene a cura dell’associazione.

In **Minori tutelati** il tutore sceglie la persona per cui operare. Può consultare la tessera e il QR, consultare e pagare le quote con pagamento online disponibile, scaricare le ricevute, avviare il rinnovo, gestire le prenotazioni e proporre modifiche anagrafiche da approvare. Le prenotazioni per un minore usano un posto e seguono disponibilità, lista d’attesa, approvazione e pagamento previsti dall’evento. Le conferme e gli aggiornamenti della prenotazione sono inviati all’account che l’ha effettuata se può ancora accedervi. La posta privata inviata al minore e le preferenze di comunicazione di quel profilo restano nel flusso anagrafico esistente.

Il minore accede con le proprie credenziali e ritrova quote, tessere, richieste e prenotazioni nella propria area. La segreteria può revocare ogni tutela e registrarne una nuova. L’accesso scade automaticamente alla fine della validità, alla maggiore età oppure quando l’account perde i requisiti di accesso. Validità e revoca vengono verificate lato server. Le azioni di governo associativo, tra cui assemblee, deleghe, voti e candidature, restano nel loro flusso con il login socio.

## Modello e aggiornamento

- `tutele` registra associazione, account, socio, periodo, verifica, autore e revoca. Supporta più tutori per minore e più minori per tutore, con periodi senza sovrapposizioni per ciascuna coppia.
- `prenotazioni.socio_tutelato_id` identifica il beneficiario quando prenota il tutore. `account_id` continua a identificare chi ha prenotato. Presenze e ricevute seguono il beneficiario.
- `accounts.socio_id` continua a identificare il proprio socio. I campi `tutore_*` già presenti mantengono il significato anagrafico. L’aggiornamento aggiunge la tabella e una colonna facoltativa, senza abilitare accessi a partire dalle email esistenti.
- I test funzionali coprono registrazione e revoca da segreteria, isolamento fra associazioni e account, scadenza, maggiore età, prenotazioni condivise con il minore e protezione delle ricevute.
