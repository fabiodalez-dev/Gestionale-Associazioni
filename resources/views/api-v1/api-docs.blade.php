@extends('layouts.app')

@section('title', 'Documentazione API - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-book me-2"></i>Documentazione API v1</h1>
            <p class="text-muted mb-0">Base URL: <code>{{ $baseUrl }}</code></p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ url('/docs/api') }}" class="btn btn-outline-primary" target="_blank" rel="noopener">
                <i class="bi bi-filetype-json me-1"></i>Reference OpenAPI (Scramble)
            </a>
            <a href="{{ route('api-keys.index') }}" class="btn btn-outline-secondary">
                <i class="bi bi-key me-1"></i>Chiavi API
            </a>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-shield-lock me-1"></i>Autenticazione</div>
        <div class="card-body">
            <p>Ogni richiesta (eccetto <code>GET /tessere/verify</code>, e <code>GET /health</code> dove è facoltativa) richiede una credenziale, in una di due forme:</p>
            <ol>
                <li>
                    <strong>Chiave API</strong> (64 caratteri esadecimali, generata dalla pagina Chiavi API):<br>
                    <code>Authorization: Bearer {api_key}</code> &nbsp;oppure&nbsp; <code>X-API-Key: {api_key}</code>
                </li>
                <li>
                    <strong>Token personale Sanctum</strong> (con abilities):<br>
                    <code>Authorization: Bearer {token}</code>
                </li>
            </ol>
            <p class="mb-0">
                Le chiavi <em>scopate</em> accedono solo ai dati della loro associazione; le chiavi <em>globali</em>
                (solo super admin) accedono a tutti i tenant e possono filtrare con <code>?associazione_id={uuid}</code>.
                Rate limit: 120 richieste/minuto per credenziale (30/min per IP su <code>/tessere/verify</code>).
            </p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-person-check me-1"></i>Permessi</div>
        <div class="card-body">
            <table class="table table-sm mb-0" data-no-schede>
                <thead><tr><th>Permesso</th><th>Cosa abilita</th></tr></thead>
                <tbody>
                    @foreach (\App\Services\ApiV1\PermessiApi::RISORSE as $risorsa => $voce)
                        @foreach ($voce['azioni'] as $azione => $dati)
                            <tr><td><code>{{ $risorsa }}:{{ $azione }}</code></td><td>{{ $voce['nome'] }}: {{ lcfirst($dati['descrizione']) }}</td></tr>
                        @endforeach
                    @endforeach
                    <tr><td><code>*</code></td><td>Accesso totale, anche a ciò che si aggiungerà con i prossimi aggiornamenti</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-exclamation-octagon me-1"></i>Formato errori</div>
        <div class="card-body">
<pre class="bg-light p-3 rounded"><code>{ "success": false, "error": "Messaggio in italiano", "code": "codice_macchina" }</code></pre>
            <table class="table table-sm mb-0" data-no-schede>
                <thead><tr><th>HTTP</th><th>Codici</th></tr></thead>
                <tbody>
                    <tr><td>400</td><td><code>invalid_tessera_id</code>, <code>missing_query</code>, <code>invalid_id</code>, <code>missing_socio</code>, <code>socio_not_active</code>, <code>certificato_non_valido</code>, <code>checkin_non_consentito</code>, <code>carnet_senza_ingressi</code>, <code>invalid_stato</code>, <code>empty_body</code>, <code>no_valid_fields</code>, <code>invalid_json</code>, <code>invalid_filter</code>, <code>missing_gettone</code>, <code>invalid_field</code> (con tutti gli errori in <code>campi</code>), <code>unexpected_field</code>, <code>missing_association</code></td></tr>
                    <tr><td>401</td><td><code>auth_missing</code>, <code>auth_invalid</code></td></tr>
                    <tr><td>403</td><td><code>key_disabled</code>, <code>association_disabled</code>, <code>key_expired</code>, <code>permission_denied</code>, <code>global_only</code>, <code>two_factor_required</code>, <code>gettone_non_valido</code>, <code>gettone_usato</code>, <code>gettone_scaduto</code></td></tr>
                    <tr><td>404</td><td><code>not_found</code>, <code>tessera_not_found</code>, <code>socio_not_found</code></td></tr>
                    <tr><td>405</td><td><code>method_not_allowed</code></td></tr>
                    <tr><td>409</td><td><code>duplicate_email</code>, <code>duplicate_codice_fiscale</code>, <code>registration_closed</code>, <code>web_form_required</code>, <code>site_disabled</code>, <code>schema_changed</code>, <code>confirmation_required</code>, <code>already_present</code>, <code>duplicate_protocollo</code>, <code>quota_not_paid</code>, <code>receipt_not_issued</code>, <code>missing_fiscal_data</code>, <code>protocollo_annullato</code>, <code>verbale_not_final</code>, <code>file_not_intact</code></td></tr>
                    <tr><td>429</td><td><code>rate_limited</code></td></tr>
                    <tr><td>500</td><td><code>db_error</code></td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-list-ul me-1"></i>Endpoint</div>
        <div class="card-body">
            <table class="table table-sm align-middle mb-0" data-no-schede>
                <thead><tr><th>Endpoint</th><th>Descrizione</th><th>Note</th></tr></thead>
                <tbody>
                    <tr><td><code>GET /health</code></td><td>Stato del servizio e versioni</td><td><span class="badge bg-success">Credenziale facoltativa</span> vedi la sezione <a href="#health">Stato del servizio</a></td></tr>
                    <tr><td><code>GET /tessere/verify?tessera_id={uuid}&amp;signature={firma}</code></td><td>Verifica tessera (QR)</td><td><span class="badge bg-success">Pubblico</span> <code>valid = stato Attiva e non scaduta</code>; <code>signature</code> è la firma presente nell'URL del QR (senza o errata: 403 <code>invalid_signature</code>)</td></tr>
                    <tr><td><code>GET /tessere</code></td><td>Lista paginata</td><td><code>page</code>, <code>limit</code> (1-100), <code>anno</code>, <code>stato</code></td></tr>
                    <tr><td><code>GET /tessere/search?q=</code></td><td>Ricerca (max 50)</td><td>q min 1 carattere</td></tr>
                    <tr><td><code>GET /tessere/{id}</code></td><td>Dettaglio</td><td>404 se di altro tenant</td></tr>
                    <tr><td><code>GET /tessere/{id}/pdf</code></td><td>PDF della tessera</td><td><code>formato</code> (<code>a4</code>, <code>cr80</code>, <code>a4-10</code>); di base quello che riceve il socio. Si rigenera ogni volta con i dati di oggi</td></tr>
                    <tr><td><code>GET /soci</code></td><td>Lista paginata</td><td><code>stato</code> whitelist</td></tr>
                    <tr><td><code>GET /soci/search?q=</code></td><td>Ricerca (max 50)</td><td>q min 2 caratteri</td></tr>
                    <tr><td><code>GET /soci/schema</code></td><td>Identificativi da usare nel <code>PUT</code>: tipi, categorie, sedi, tag e campi personalizzati, anche quelli senza valore</td><td>Basta anche il solo <code>soci:write</code>. Con una chiave globale serve <code>associazione_id</code></td></tr>
                    <tr><td><code>GET /soci/{id}</code></td><td>Dettaglio con tag, campi personalizzati, consensi e ultime 5 tessere</td><td></td></tr>
                    <tr><td><code>PUT /soci/{id}</code></td><td>Aggiornamento parziale</td><td>Ciò che manca resta com'era. Anagrafica: <code>nome</code>, <code>cognome</code>, <code>email</code>, <code>telefono</code>, <code>indirizzo</code>, <code>citta</code>, <code>provincia</code>, <code>cap</code>, <code>codice_fiscale</code>, <code>data_nascita</code>, <code>sesso</code>, <code>luogo_nascita</code>, <code>provincia_nascita</code>, <code>tutore_nome</code>, <code>tutore_telefono</code>, <code>tutore_email</code>, <code>tutore_codice_fiscale</code>. Altro: <code>stato</code>, <code>note</code>, <code>tipo_socio_id</code>, <code>categoria_socio_id</code>, <code>sede_id</code>, <code>volontario_attivo</code>, <code>email_opt_out</code> (solo <code>true</code>), <code>tag_ids</code> (l'elenco completo dei tag), <code>custom_field</code> (id del campo e valore)</td></tr>
                    <tr><td><code>GET /soci/{id}/note</code></td><td>Note interne: prima le fissate, poi le più recenti</td><td>Il socio non le vede nell'area soci, ma sono nella copia dei suoi dati personali che può scaricare</td></tr>
                    <tr><td><code>POST /soci/{id}/note</code></td><td>Aggiunge una nota senza toccare le altre</td><td>Body: <code>testo</code> (max 5000), <code>fissata</code>. Nella scheda si vede quale chiave o token l'ha scritta</td></tr>
                    <tr><td><code>GET /iscrizioni/schema</code></td><td>Campi, consensi e documenti del modulo</td><td>Basta anche il solo <code>iscrizioni:write</code>. <code>informativa_url</code> è l'informativa da mostrare; <code>versione</code> cambia con consensi e documenti. Tipi di socio e sedi sono solo informativi: li assegna la segreteria. Con una chiave globale serve <code>associazione_id</code></td></tr>
                    <tr><td><code>GET /iscrizioni</code></td><td>Domande di iscrizione, dalla più recente</td><td><code>stato</code> (<code>in_attesa</code>, <code>approvata</code>, <code>rifiutata</code>)</td></tr>
                    <tr><td><code>GET /iscrizioni/{id}</code></td><td>Dettaglio con i dati inviati e i consensi</td><td><code>dati_form</code> è vuoto dopo la pulizia chiesta dalle regole di conservazione</td></tr>
                    <tr><td><code>POST /iscrizioni</code></td><td>Nuova domanda</td><td>Solo i campi di <code>/iscrizioni/schema</code>, con <code>privacy: true</code>. Di base chi si iscrive riceve l'email con il link di conferma (202) e la domanda nasce al clic. <code>conferma_email: false</code> se l'email è già verificata, solo con la preiscrizione (201). Facoltativi <code>ip_richiedente</code>, <code>referral_codice</code> e <code>versione</code>: con quella letta dallo schema, se nel frattempo i testi sono cambiati la domanda è rifiutata (409)</td></tr>
                    <tr><td><code>GET /eventi</code></td><td>Lista paginata</td><td><code>futuri=1</code>, <code>oggi=1</code>, <code>stato_pubblicazione</code>, <code>pubblici=1</code> per i soli eventi pubblicati e aperti a tutti: è quello giusto per un sito. Senza filtri escono anche bozze ed eventi riservati ai soci. <code>data_evento</code> è l'ora italiana senza fuso, <code>data_inizio</code> e <code>data_fine</code> hanno il fuso; <code>prenotabile</code> dice se si può prenotare adesso, anche solo per la lista d'attesa; <code>posti_disponibili</code> è <code>null</code> se non c'è un limite, e cambia a ogni prenotazione senza che parta un avviso. <code>scheda_uscita</code> (anche nel dettaglio) è <code>null</code> o le voci scritte: <code>difficolta</code>, <code>distanza_km</code>, <code>dislivello_m</code>, <code>durata_ore</code>, <code>equipaggiamento</code>, <code>accessibilita_motoria</code>, <code>accessibilita_sensoriale</code>, <code>trasporto_pubblico</code></td></tr>
                    <tr><td><code>GET /eventi/{id}</code></td><td>Dettaglio</td><td>I <code>partecipanti</code> solo con <code>eventi.partecipanti:read</code></td></tr>
                    <tr><td><code>POST /eventi/{id}/checkin</code></td><td>Check-in di un socio o di un biglietto</td><td>Body: <code>codice</code> (il testo letto dallo scanner) | <code>socio_id</code> | <code>tessera_id</code> | <code>numero_tessera</code> | <code>numero_socio</code> (idempotente)</td></tr>
                    <tr><td><code>GET /quote</code></td><td>Lista paginata</td><td><code>anno</code>, <code>stato</code>, <code>codice_pagamento</code> (quello della causale del bonifico: maiuscole e spazi non contano). In ogni quota <code>stato</code> dice solo <code>Pagata</code> o <code>Da Pagare</code>, scadute comprese; <code>stato_calcolato</code> distingue anche <code>Scaduta</code> e <code>In Scadenza</code> (entro 30 giorni). Il filtro <code>stato</code> li accetta tutti e quattro: <code>Da Pagare</code> comprende anche le scadute e quelle in scadenza. Le quote aperte di chi è nel cestino compaiono solo cercando il loro <code>codice_pagamento</code></td></tr>
                    <tr><td><code>POST /quote</code></td><td>Crea una quota da pagare</td><td>Con il permesso <code>quote:write</code>. Body: <code>socio_id</code>, <code>anno</code>, <code>importo</code> (le riduzioni automatiche non si applicano), facoltativi <code>tipo</code>, <code>data_scadenza</code>, <code>note</code>. Con <code>non_duplicare: true</code>, se il socio ne ha già una dello stesso anno e tipo, anche pagata o <code>annullata</code>, risponde con quella (200). È sempre una quota associativa: pagandola un socio attivo riceve la tessera di quell'anno. Per una persona non ammessa risponde <code>invalid_field</code> su <code>socio_id</code></td></tr>
                    <tr><td><code>GET /quote/{socio_id}</code></td><td>Quote di un socio</td><td>Senza paginazione</td></tr>
                    <tr><td><code>GET /quote/dettaglio/{id}</code></td><td>Una quota</td><td></td></tr>
                    <tr><td><code>POST /quote/dettaglio/{id}/paga</code></td><td>Registra un pagamento già ricevuto, con prima nota, ricevuta e tessera</td><td>Con il permesso <code>quote.pagamenti:write</code>. Body: <code>importo</code>, <code>metodo</code> (<code>contanti</code>, <code>bonifico</code>, <code>carta</code>, <code>altro</code>), <code>data_pagamento</code>, facoltativi <code>pagante_nome</code> e <code>pagante_codice_fiscale</code>. Altrimenti 409: <code>quota_already_paid</code>, <code>amount_mismatch</code>, <code>sepa_in_progress</code></td></tr>
                    <tr><td><code>POST /quote/dettaglio/{id}/link-pagamento</code></td><td>Pagina dove il socio paga, con le coordinate per il bonifico</td><td>Con il permesso <code>quote.pagamenti:write</code>, senza body. Finché vale, il link resta lo stesso. Altrimenti 409: <code>quota_already_paid</code>, <code>payments_not_configured</code></td></tr>
                    <tr><td><code>GET /quote/dettaglio/{id}/ricevuta.pdf</code></td><td>PDF della ricevuta, solo se già emessa</td><td>Altrimenti 409: <code>quota_not_paid</code>, <code>receipt_not_issued</code> (dopo un pagamento appena registrato riprova tra qualche secondo) o <code>missing_fiscal_data</code>, con l'elenco in <code>mancanti</code>; <code>senza_detrazione=1</code> la scarica senza la nota</td></tr>
                    <tr><td><code>GET /donazioni</code>, <code>GET /donazioni/{id}</code></td><td>Donazioni, dalla più recente</td><td><code>stato</code>. Di quelle anonime il donatore è <code>null</code>; con un token, email e codice fiscale solo a chi li vede nel gestionale</td></tr>
                    <tr><td><code>POST /donazioni</code></td><td>Registra una donazione già ricevuta altrove: prima nota, ricevuta (se l'associazione la emette) e dati per il 730</td><td>Body: <code>importo</code>, <code>pagata_at</code>, <code>gateway</code> (@foreach (\App\Http\Controllers\Api\V1\DonazioneApiController::metodi() as $metodo)<code>{{ $metodo }}</code>{{ $loop->last ? '' : ', ' }}@endforeach), <code>donatore_nome</code> (facoltativo se <code>anonimo</code>), <code>donatore_email</code>, <code>donatore_codice_fiscale</code>, <code>transaction_id</code>, <code>anonimo</code>, <code>no_precompilata</code>, <code>raccolta_id</code>, <code>invia_email_ricevuta</code> (di base <code>false</code>). <strong>Non mandare i pagamenti partiti dalla pagina «Dona» del gestionale</strong>: si registrano già da soli. Manda sempre <code>transaction_id</code>: la stessa coppia con <code>gateway</code> non si registra due volte (200 con <code>already_exists</code>; se l'importo è diverso, 409 <code>amount_mismatch</code>). Usa <code>stripe</code>, <code>paypal</code> e <code>satispay</code> solo per gli incassi arrivati sul conto collegato al gestionale, con il loro identificativo; per chi versa con un bonifico, come le piattaforme di raccolta fondi, <code>bonifico</code></td></tr>
                    <tr><td><code>GET /donazioni/{id}/ricevuta.pdf</code></td><td>PDF della ricevuta, solo se già emessa</td><td>Con il permesso <code>donazioni.ricevute:read</code>. Altrimenti 409: <code>receipt_not_issued</code> (dopo una donazione appena arrivata riprova tra qualche secondo) o <code>anonymous_donation</code></td></tr>
                    <tr><td><code>GET /prenotazioni</code>, <code>GET /prenotazioni/{id}</code></td><td>Prenotazioni agli eventi; nel dettaglio tariffe e partecipanti</td><td><code>evento_id</code>, <code>stato</code>. Con un token i <code>partecipanti</code> escono solo se chi lo possiede può modificare l'evento</td></tr>
                    <tr><td><code>GET /banca</code></td><td>Conti, con l'IBAN e quante righe aspettano un abbinamento</td><td>Con una credenziale globale serve <code>associazione_id</code>, anche per le due voci sotto</td></tr>
                    <tr><td><code>POST /banca/importa</code></td><td>Importa un estratto conto. Le righe già presenti non si ripetono: puoi rimandarle</td><td><code>multipart/form-data</code> con <code>file</code> (XML CAMT.053, CSV o Excel, fino a 5 MB), oppure JSON con <code>righe</code>: <code>data</code>, <code>importo</code> (negativo per le uscite), <code>descrizione</code> e <code>iban_conto</code>, l'IBAN del conto <strong>dell'associazione</strong>, non di chi paga. Facoltativi <code>conto_id</code> e <code>abbina_sicure</code>, che chiede anche il permesso <code>banca.abbinamenti:write</code>. Lo stesso permesso serve perché una riga già abbinata, rimandata con il suo conto, sposti lì anche il movimento. Manda giornate complete e solo movimenti contabilizzati, e per ogni conto usa sempre la stessa fonte: due bonifici uguali in due invii diversi contano come uno, e lo stesso bonifico con una causale scritta diversamente conta come due</td></tr>
                    <tr><td><code>POST /banca/abbina</code></td><td>Abbina le righe con un solo candidato sicuro e registra incassi e pagamenti</td><td>Con il permesso <code>banca.abbinamenti:write</code>. <code>abbinate</code> e <code>da_verificare</code> riguardano tutte le righe dell'associazione, non solo l'ultimo invio</td></tr>
                    <tr><td><code>GET /verbali</code>, <code>GET /verbali/{id}</code></td><td>Verbali, senza il testo; nel dettaglio nome, dimensione e SHA-256 degli allegati</td><td><code>anno</code>, <code>tipo_riunione</code>, <code>approvato</code> (<code>1</code> o <code>0</code>)</td></tr>
                    <tr><td><code>GET /verbali/{id}/pdf</code>, <code>GET /verbali/{id}/allegati/{allegato_id}</code></td><td>PDF e allegati di un verbale approvato o firmato da tutti</td><td>Con il permesso <code>verbali.pdf:read</code>; di una bozza 409 <code>verbale_not_final</code>. Il PDF si genera a ogni richiesta: la sua impronta cambia ogni volta, calcolala quando lo archivi</td></tr>
                    <tr><td><code>GET /registri/protocollo</code>, <code>GET /registri/soci</code>, anche con <code>/{id}</code></td><td>Copie archiviate del registro di protocollo; del libro soci e del registro dei volontari</td><td><code>anno</code>, <code>tipo</code>. Un permesso ciascuno: <code>registri.protocollo:read</code> e <code>registri.soci:read</code>. Un registro lungo ha più parti con lo stesso <code>lotto</code>; se <code>annullato_il</code> non è <code>null</code> c'è una copia più recente</td></tr>
                    <tr><td><code>GET /registri/protocollo/{id}/pdf</code>, <code>GET /registri/soci/{id}/pdf</code></td><td>Il file archiviato, sempre lo stesso</td><td>L'impronta è nell'intestazione <code>X-Document-Sha256</code>. Se il file manca o è cambiato, 409 <code>file_not_intact</code></td></tr>
                    <tr><td><code>GET /annunci</code>, <code>GET /annunci/{id}</code></td><td>Annunci e convocazioni della bacheca</td><td><code>pubblici=1</code> per i soli visibili adesso e aperti a tutti: è quello giusto per un sito. Senza, escono anche bozze, programmati, scaduti e riservati ai soci</td></tr>
                    <tr><td><code>GET /moduli</code></td><td>Moduli online con le domande e il numero di risposte</td><td></td></tr>
                    <tr><td><code>GET /moduli/{id}/risposte</code>, <code>GET /moduli/{id}/risposte/{risposta_id}</code></td><td>Risposte a un modulo</td><td>Solo quelle ancora conservate</td></tr>
                    <tr><td><code>GET /moduli/{id}/risposte/{risposta_id}/allegati/{allegato_id}</code></td><td>File caricato o immagine di una firma</td><td>L'elenco è in <code>allegati</code>, nella risposta</td></tr>
                    <tr><td><code>GET /attivita</code></td><td>Attività e promemoria della segreteria</td><td><code>stato</code> (<code>aperta</code>, <code>completata</code>), <code>assegnatario_id</code>, <code>scadenza</code></td></tr>
                    <tr><td><code>POST /attivita</code></td><td>Nuova attività</td><td>Body: <code>titolo</code>, <code>descrizione</code>, <code>scadenza</code>, <code>assegnatario_id</code>, <code>socio_id</code> oppure <code>evento_id</code>. Con <code>non_duplicare: true</code>, se ce n'è già una aperta con lo stesso titolo e collegamento risponde con quella (200). L'email di promemoria parte la mattina del giorno di scadenza, solo a chi è assegnata</td></tr>
                    <tr><td><code>PUT /attivita/{id}</code></td><td>Aggiornamento parziale</td><td><code>stato: completata</code> la chiude, <code>aperta</code> la riapre</td></tr>
                    <tr><td><code>GET /protocollo</code>, <code>GET /protocollo/{id}</code></td><td>Registrazioni del protocollo; nel dettaglio nome, dimensione e SHA-256 degli allegati</td><td><code>anno</code>, <code>verso</code> (<code>entrata</code>, <code>uscita</code>), <code>mezzo</code>, <code>cerca</code>, <code>identificativo_messaggio</code></td></tr>
                    <tr><td><code>POST /protocollo</code></td><td>Registra e assegna il numero, che poi non si elimina</td><td>Body: <code>verso</code>, <code>mezzo</code> (@foreach (array_keys(\App\Models\RegistrazioneProtocollo::MEZZI) as $mezzo)<code>{{ $mezzo }}</code>{{ $loop->last ? '' : ', ' }}@endforeach), <code>data</code>, <code>corrispondente</code> (max 200), <code>oggetto</code> (max 255), <code>identificativo_messaggio</code>; facoltativi <code>riferimento</code>, <code>scadenza_il</code>, <code>precedente_id</code>, <code>progetto_id</code>. L'identificativo è il <code>Message-ID</code> oppure l'<code>identificativo</code> di <code>daticert.xml</code>: scegline uno e usa sempre quello. Se c'è già, anche annullato, risponde 409 <code>duplicate_protocollo</code> con numero e allegati presenti. Le ricevute di accettazione e consegna vanno escluse prima</td></tr>
                    <tr><td><code>PUT /protocollo/{id}</code></td><td>Termine e collegamenti; il resto di una registrazione numerata non cambia</td><td>Body: <code>scadenza_il</code>, <code>evasa</code>, <code>precedente_id</code>, <code>progetto_id</code>. Ciò che manca resta com'era, <code>null</code> svuota. Se è annullata, 409 <code>protocollo_annullato</code></td></tr>
                    <tr><td><code>GET /protocollo/{id}/allegati/{allegato_id}</code></td><td>Scarica un documento</td><td>Con il permesso <code>protocollo.allegati:read</code>. L'elenco è in <code>allegati</code>, nel dettaglio. JPEG, PNG e WebP possono essere stati ridotti: il loro SHA-256 è quello del file com'è arrivato</td></tr>
                    <tr><td><code>POST /protocollo/{id}/allegati</code></td><td>Aggiunge un file alla registrazione</td><td><code>multipart/form-data</code> con <code>file</code>, fino a 20 MB, <code>.eml</code> compreso. Lo stesso file mandato due volte non si duplica (200)</td></tr>
                    <tr><td><code>GET /segreteria</code>, <code>GET /segreteria/{id}</code></td><td>Richieste dei soci alla segreteria; nel dettaglio i messaggi</td><td><code>stato</code> (@foreach (array_keys(\App\Models\RichiestaSegreteria::STATI) as $stato)<code>{{ $stato }}</code>{{ $loop->last ? '' : ', ' }}@endforeach), <code>da_rispondere</code> (<code>1</code> o <code>0</code>), <code>argomento</code> (@foreach (array_keys(\App\Models\RichiestaSegreteria::ARGOMENTI) as $argomento)<code>{{ $argomento }}</code>{{ $loop->last ? '' : ', ' }}@endforeach), <code>assegnata_a</code></td></tr>
                    <tr><td><code>GET /segreteria/{id}/messaggi/{messaggio_id}/allegato</code></td><td>File allegato a un messaggio</td><td>Se c'è, nel messaggio <code>allegato</code> ne dice nome e dimensione</td></tr>
                    <tr><td><code>POST /segreteria/{id}/risposte</code></td><td>Risponde al socio, che riceve anche un'email</td><td>Body: <code>testo</code> (max 5000), facoltativo <code>chiudi: true</code>. La stessa risposta mandata due volte di fila non si ripete (200). <code>avvisato</code> è <code>false</code> se manca un indirizzo email che funziona, <code>null</code> se la risposta c'era già. Con una chiave API il socio legge «Segreteria» come autore</td></tr>
                    <tr><td><code>PUT /segreteria/{id}</code></td><td>Incaricato e chiusura</td><td>Body: <code>assegnata_a</code> (una persona che può occuparsene, o <code>null</code>), <code>stato</code> (<code>chiusa</code>, oppure <code>in_corso</code> per riaprire). Ciò che manca resta com'era</td></tr>
                    <tr><td><code>GET /appuntamenti</code></td><td>Appuntamenti con la segreteria, in ordine di ora</td><td><code>dal</code>, <code>al</code> (AAAA-MM-GG, compresi), <code>sede_id</code>, <code>includi_disdetti=1</code></td></tr>
                    <tr><td><code>POST /azioni-esterne/verifica</code></td><td>Verifica il gettone di un'azione esterna</td><td>Body: <code>gettone</code>, <code>azione_id</code>. Vale una volta sola</td></tr>
                    <tr><td><code>GET /associazioni</code></td><td>Elenco associazioni attive</td><td><span class="badge bg-warning text-dark">Solo chiavi globali</span></td></tr>
                </tbody>
            </table>
            <p class="text-muted small mt-2 mb-0">
                Le liste supportano anche filtri e ordinamenti avanzati in stile JSON:API
                (<code>filter[stato]=Attiva</code>, <code>sort=-anno_validita</code>) — vedi la reference OpenAPI.
            </p>
        </div>
    </div>

    <div class="card mb-4" id="health">
        <div class="card-header"><i class="bi bi-heart-pulse me-1"></i>Stato del servizio (<code>GET /health</code>)</div>
        <div class="card-body">
            <p>
                Serve a un client per capire se il servizio risponde, con quale versione del gestionale e dell'API,
                e cosa può fare con la propria credenziale. La credenziale è <strong>facoltativa</strong>: se manca, la
                risposta contiene solo stato e versioni; se è presente ma non valida, la risposta è un errore
                401/403 come per gli altri endpoint, non la risposta pubblica.
            </p>
<pre class="bg-light p-3 rounded"><code>{ "success": true, "status": "ok", "app_version": "{{ config('update.version') }}", "api_version": "v1" }</code></pre>
            <p>Con una credenziale valida si aggiungono:</p>
            <ul>
                <li><code>associazione</code>: <code>id</code> e <code>nome</code> dell'associazione della credenziale (<code>null</code> per le chiavi e i token globali; omesso se la credenziale non può leggere alcuna risorsa);</li>
                <li><code>moduli.risorse</code>: per ogni voce della tabella dei permessi, se la credenziale può leggere (<code>read</code>) e scrivere (<code>write</code>). <code>eventi.write</code> dice se può fare il check-in;</li>
                <li><code>moduli.flag</code> (solo credenziali di un'associazione con almeno un permesso <code>read</code>): <code>frontend_pubblico</code>, <code>iscrizioni_aperte</code>, <code>rubrica</code>, <code>google_calendar</code>, gli interruttori già presenti nelle impostazioni dell'associazione;</li>
                <li><code>credenziale</code>: <code>tipo</code> (<code>chiave</code> o <code>token</code>) e <code>id</code>, gli stessi che un webhook riporta quando la modifica è partita da qui.</li>
            </ul>
            <p class="mb-0 text-muted small">
                Se il database non risponde, l'endpoint restituisce HTTP 503 con <code>status: "error"</code>.
                Il rate limit è quello degli endpoint autenticati, per IP quando manca la credenziale.
            </p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-code-slash me-1"></i>Esempi client</div>
        <div class="card-body">
            <ul class="nav nav-tabs" role="tablist">
                <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-curl" type="button" role="tab">cURL</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-js" type="button" role="tab">JavaScript</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-py" type="button" role="tab">Python</button></li>
                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-php" type="button" role="tab">PHP</button></li>
            </ul>
            <div class="tab-content pt-3">
                <div class="tab-pane fade show active" id="tab-curl" role="tabpanel">
<pre class="bg-light p-3 rounded mb-0"><code>curl -H "Authorization: Bearer LA_TUA_API_KEY" \
  "{{ $baseUrl }}/soci?page=1&limit=20&stato=Attivo"</code></pre>
                </div>
                <div class="tab-pane fade" id="tab-js" role="tabpanel">
<pre class="bg-light p-3 rounded mb-0"><code>const res = await fetch('{{ $baseUrl }}/tessere/search?q=rossi', {
  headers: { Authorization: 'Bearer LA_TUA_API_KEY' }
});
const data = await res.json();</code></pre>
                </div>
                <div class="tab-pane fade" id="tab-py" role="tabpanel">
<pre class="bg-light p-3 rounded mb-0"><code>import requests

r = requests.get(
    "{{ $baseUrl }}/quote",
    headers={"Authorization": "Bearer LA_TUA_API_KEY"},
    params={"anno": 2026},
)
print(r.json())</code></pre>
                </div>
                <div class="tab-pane fade" id="tab-php" role="tabpanel">
<pre class="bg-light p-3 rounded mb-0"><code>$ch = curl_init('{{ $baseUrl }}/eventi?futuri=1');
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer LA_TUA_API_KEY']);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$data = json_decode(curl_exec($ch), true);</code></pre>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-qr-code me-1"></i>QR code e app mobile</div>
        <div class="card-body">
            <p>
                Il QR code stampato sulla tessera contiene un URL con il parametro <code>t</code> uguale all'UUID
                della tessera. Il flusso dell'app di scansione è:
            </p>
            <ol>
                <li>Scansiona il QR: l'URL contiene l'UUID della tessera (ultimo segmento del percorso, <code>t</code>) e la firma (parametro <code>signature</code>).</li>
                <li><strong>Verifica</strong> (senza autenticazione): <code>GET {{ $baseUrl }}/tessere/verify?tessera_id={t}&amp;signature={signature}</code> → campo <code>valid</code>. Il solo UUID non basta: senza firma valida la risposta è 403.</li>
                <li><strong>Check-in evento</strong> (con API key, permesso <code>eventi.checkin:write</code>):
                    <code>POST {{ $baseUrl }}/eventi/{evento_id}/checkin</code> con body <code>{"codice": "testo letto"}</code>:
                    il server riconosce il QR della tessera, quello del biglietto, i codici <code>PRN-…</code> e i numeri di tessera e di socio.
                    Per un biglietto la risposta ha <code>biglietto</code> e <code>posti_registrati</code> al posto di <code>socio</code>.
                    Per una lettura fatta senza rete aggiungi <code>letto_il</code> (es. <code>2027-05-10T09:00:00+02:00</code>): l'ingresso porta quell'ora, entro 30 giorni.
                    Con la tessera scaduta il check-in è rifiutato (<code>tessera_non_valida</code>).
                    La risposta include <code>already_checked_in</code> (il check-in è idempotente).
                    Con la modalità ASD attiva il certificato medico scaduto o mancante può rifiutare il check-in
                    (<code>certificato_non_valido</code>) o aggiungere alla risposta l'elenco <code>avvisi</code>: motivo e avvisi
                    arrivano solo a una chiave con il permesso <code>soci:read</code>, le altre ricevono <code>checkin_non_consentito</code>.
                    Il check-in a una lezione di un corso scala un ingresso dal carnet del socio (una volta per lezione; il campo
                    <code>carnet</code> riporta gli ingressi residui); senza ingressi né abbonamento al corso la risposta ha un avviso
                    oppure, se l'associazione lo ha scelto, è rifiutata con <code>carnet_senza_ingressi</code>.</li>
            </ol>
            <p class="mb-0 text-muted small">
                Per la scansione in browser è possibile usare la libreria <code>html5-qrcode</code>; la pagina
                <a href="{{ route('eventi.checkin') }}">/checkin</a> integrata implementa già l'intero flusso.
            </p>
        </div>
    </div>
@endsection
