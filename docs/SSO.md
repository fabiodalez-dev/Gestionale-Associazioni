# Accesso con l'SSO dell'associazione

Gli operatori possono entrare con il provider **OpenID Connect** dell'organizzazione (Keycloak, Authentik, Authelia, Zitadel…) o con Google Workspace. Si configura in **Impostazioni di sistema**, schede «Accesso OpenID Connect» e «Accesso con Google». Questa guida raccoglie i casi che nella pagina non ci stanno.

Ognuno collega il proprio account dal **Profilo**, oppure dal link dell'invito. L'email non basta mai: può cambiare o passare a un'altra persona.

## Un solo accesso

1. Collega il tuo account dal Profilo, esci e prova a rientrare con il provider.
2. In **Impostazioni di sistema → Sicurezza** accendi **Solo SSO**. La pagina controlla prima che tu possa ancora entrare e che il provider sappia chiedere di nuovo l'accesso.
3. Se vuoi evitare anche la pagina di accesso, accendi **Con Solo SSO, vai subito al servizio**. Funziona con un solo servizio attivo. Dopo un'uscita, alla scadenza della sessione e quando c'è un messaggio da leggere la pagina resta ferma. Chi arriva da fuori non vede più il link per iscrivere un'associazione: se le iscrizioni sono aperte, pubblica tu l'indirizzo `https://<il-tuo-dominio>/login?uscita=1` o quello del modulo.

Dal portale del provider si può entrare direttamente con `https://<il-tuo-dominio>/accesso/oidc`. Su Authentik è il campo *Launch URL* dell'applicazione.

Se il provider smette di funzionare, dal server:

```bash
php artisan admin:recupera-accesso --disattiva-solo-sso
```

## Azioni delicate

Backup, esportazioni e impostazioni di sistema chiedono di rifare l'accesso al provider. Il gestionale manda `prompt=login` e `max_age=30` e accetta la risposta solo se `auth_time`, nell'ID token, dice che l'accesso è appena avvenuto. Non c'è un'opzione per saltare questo controllo: a chi trova un computer acceso basterebbe la sessione rimasta aperta sul provider.

## I soci nell'area soci

Anche i soci possono entrare con lo stesso provider OpenID Connect. È spento: ogni associazione lo accende in «Configurazioni → Area dei soci». Google, che è solo per il pannello, qui non c'è.

1. Il socio sceglie una password al primo accesso, come sempre. Serve anche dopo: chi non ne ha una non entra.
2. Dal profilo dell'area soci, in «Entrare con …», scrive la password e collega il suo account. Riceve un'email di avviso.
3. Da quel momento usa «Accedi con …» nella pagina di accesso. Chi è socio di più associazioni collega ogni scheda e poi sceglie in quale entrare.

Sul provider non c'è niente da aggiungere: l'indirizzo di ritorno è quello del pannello. I soci devono però poter usare l'applicazione anche lì, per esempio nelle sue regole di accesso. `OIDC_LOGIN_GROUPS` riguarda solo il pannello, e dall'area soci il pannello non si apre mai.

- Il collegamento si fa solo dal profilo del socio, mai in automatico con la stessa email: con l'area soci si vota. Dalla scheda del socio un operatore può solo toglierlo.
- Si toglie da solo se cambiano la password o l'email, se il socio esce o va nel cestino, e quando la sua scheda viene unita a un'altra. Con il collegamento cade anche l'area soci aperta da lì.
- L'accesso con il provider non vale come conferma dell'identità: per aggiungere una passkey o scollegare l'account serve la password.
- Con il «Back-Channel Logout URI» scritto nelle impostazioni, uscire dal provider chiude anche l'area soci aperta da lì, alla prima pagina aperta dopo. Un'area soci aperta con la password resta aperta: si chiude se cambia la password del socio, o se passa a uno stato che non dà accesso, come «Radiato».

## Authentik

- Nel provider scegli una **Signing Key**: gli ID token vanno firmati con una chiave asimmetrica.
- Copia l'issuer compresa la barra finale.
- Per il filtro sui gruppi aggiungi `profile` agli scope.
- Per chiudere il gestionale a chi esce da Authentik scrivi in *Logout URI* `https://<il-tuo-dominio>/accesso/oidc/uscita` e lascia *Logout Method*, che compare subito dopo, su **Back-channel**.

L'accesso si prova in automatico con un Authentik vero, nelle versioni 2026.11 e 2026.8.

### Authentik con Google Workspace

Quando l'accesso ad Authentik passa da Google:

- **Usa Authentik 2026.8.4 o successivo.** Prima, chi aveva già una sessione aperta si fermava su Authentik con «Flow does not apply to current user» ([#26785](https://github.com/goauthentik/authentik/pull/26785)). Se non puoi aggiornare, nel flow `default-source-authentication` togli l'obbligo di non essere già autenticati.
- Authentik non chiede a Google di ripetere la password: la conferma dimostra un nuovo passaggio, non che la password sia stata riscritta. Per una prova più forte aggiungi a quel flow una *Authenticator Validation Stage*, prima del login.
- Nel gestionale tieni accesa la verifica in due passaggi: le azioni delicate chiedono anche il codice.

Senza Authentik in mezzo, l'accesso con Google del gestionale funziona già anche con «Solo SSO»; le azioni delicate si confermano con il codice.

## Zitadel

Per far entrare solo chi ha un ruolo:

1. Nel progetto accendi **Assert Roles on Authentication**, che nelle versioni recenti si chiama **Return user roles during authentication**.
2. Nell'applicazione, tra le opzioni dei token, accendi **User Roles Inside ID Token**.
3. Nel gestionale scrivi i ruoli in «Gruppi ammessi» e, in «Dichiarazione con i gruppi», `urn:zitadel:iam:org:project:<ID del progetto>:roles`.

Da sapere:

- A chi non ha nessun ruolo Zitadel non manda la dichiarazione: la persona legge che il provider «non dice di quali gruppi fai parte».
- Conta solo il nome del ruolo. Se condividi il progetto con altre organizzazioni, vale anche quello assegnato da loro. Entra comunque solo chi ha già collegato il proprio account.
- L'email serve solo a mostrare nel Profilo quale account è collegato. Per averla accendi anche **User Info inside ID Token**, nelle versioni recenti **Include user's profile info in the ID Token**.

Con «Solo SSO» acceso il filtro non si può accendere, per non chiudere fuori tutti: spegni «Solo SSO», salva il filtro, prova a entrare e poi riaccendilo.
