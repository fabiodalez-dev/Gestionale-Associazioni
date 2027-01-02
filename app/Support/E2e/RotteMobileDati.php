<?php

namespace App\Support\E2e;

use App\Models\Abilitazione;
use App\Models\Account;
use App\Models\AffiliazioneSportiva;
use App\Models\Annuncio;
use App\Models\ApiKey;
use App\Models\Appuntamento;
use App\Models\ArticoloMateriale;
use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\AzioneEsterna;
use App\Models\AzioneEsternaChiamata;
use App\Models\Bando;
use App\Models\Beneficiario;
use App\Models\BilancioSociale;
use App\Models\CandidaturaVolontario;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\CompensoIstruttore;
use App\Models\ComunicazioneProgrammata;
use App\Models\ConsegnaMateriale;
use App\Models\ContattoEsterno;
use App\Models\Conto;
use App\Models\ContributoCinquePerMille;
use App\Models\Convenzione;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Discussione;
use App\Models\DiscussioneSpazio;
use App\Models\DistintaBonifici;
use App\Models\DistintaSepa;
use App\Models\DonazioneRicorrente;
use App\Models\Elezione;
use App\Models\EmailLog;
use App\Models\Evento;
use App\Models\FasciaAppuntamento;
use App\Models\FatturaEmessa;
use App\Models\FirmaDocumento;
use App\Models\Importazione;
use App\Models\ImportazioneErrore;
use App\Models\Intervento;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\Lettera;
use App\Models\MandatoSepa;
use App\Models\ManifestazioneSorte;
use App\Models\Mansione;
use App\Models\ManualeEsecuzione;
use App\Models\ManualePagina;
use App\Models\MessaggioSegreteria;
use App\Models\ModelloEsportazione;
use App\Models\ModuloOnline;
use App\Models\Movimento;
use App\Models\MovimentoRicorrente;
use App\Models\OraIstruttore;
use App\Models\PassaggioAuto;
use App\Models\PassaggioConsegne;
use App\Models\PianoAbbonamento;
use App\Models\PraticaRegistro;
use App\Models\Prenotazione;
use App\Models\PrenotazioneSpazio;
use App\Models\Progetto;
use App\Models\Proposta;
use App\Models\Quota;
use App\Models\RaccoltaFondi;
use App\Models\ResponsabileSafeguarding;
use App\Models\RevisioneInventario;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaFirma;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoSpese;
use App\Models\Riunione;
use App\Models\RubricaContatto;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\Sondaggio;
use App\Models\Spazio;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\TesseraTemplate;
use App\Models\TipoAbilitazione;
use App\Models\TipoServizio;
use App\Models\TrattamentoDati;
use App\Models\Turno;
use App\Models\Utente;
use App\Models\VersioneTesto;
use App\Models\ViolazioneDati;
use App\Models\VocePassaggioConsegne;
use App\Models\VolontarioRegistro;
use App\Models\WebhookUscita;
use App\Services\Soci\NumeroProgressivoService;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\Disegno\DisposizioniTessera;
use App\Settings\AppuntamentiSettings;
use App\Settings\BeneficiariSettings;
use App\Settings\CorsiSettings;
use App\Settings\PrestitiSettings;
use App\Settings\RecessoSettings;
use App\Settings\TelegramSettings;
use App\Settings\VitaSocialeSettings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Dati minimi del tenant e2e perché le pagine di dettaglio della spec
 * 21-mobile-390 abbiano un record da aprire. Idempotente: il socio
 * SOCIO_EMAIL fa da segnaposto, se esiste i dati ci sono già.
 *
 * Solo per la suite E2E (usa le factory, dipendenza di sviluppo).
 */
final class RotteMobileDati
{
    public const SOCIO_EMAIL = 'socio-mobile@example.com';

    public const SOCIO_PASSWORD = 'SocioE2e!2026';

    /** Account verificato creato dal reset delle fixture. */
    public const ACCOUNT_EMAIL = 'verificata@example.com';

    public function prepara(Associazione $tenant): void
    {
        // Modalità ASD/SSD (issue #83): senza, le sue pagine rispondono 404
        if (! $tenant->asd()->attiva) {
            $tenant->asd()->aggiorna(['attiva' => true]);
        }
        $tenant->impostazioni(CorsiSettings::class)->aggiorna(['area_istruttori' => true, 'schede_minori' => true]);
        $tenant->impostazioni(RecessoSettings::class)->aggiorna(['attivo' => true, 'testo' => 'La quota già versata non si restituisce.', 'regola_data' => 'Dalla fine del mese.']);
        // Token finto: la spec apre solo l'anteprima del messaggio
        $tenant->impostazioni(TelegramSettings::class)->aggiorna(['attivo' => true, 'canale' => '@circolo_e2e', 'token_cifrato' => Crypt::encryptString('123456789:'.str_repeat('A', 35))]);

        $esistente = Socio::withoutGlobalScopes()->where('email', self::SOCIO_EMAIL)->first();
        if ($esistente !== null) {
            $this->preparaCorsi($tenant, $esistente);
            $this->preparaSpazi($tenant, $esistente);
            $this->preparaIstruttori($tenant, $esistente);
            $this->preparaSquadre($tenant, $esistente);
            $this->preparaAbilitazioni($tenant, $esistente);
            $this->preparaInfortuni($tenant);
            $this->preparaBeneficiari($tenant);
            $this->preparaLotteria($tenant);
            $this->preparaModulo($tenant);
            $this->preparaDisegnoTessera($tenant);
            $this->preparaModelloEsportazione($tenant);
            $this->preparaVolontariato($tenant);

            return;
        }

        $id = $tenant->id;
        $numeri = app(NumeroProgressivoService::class);

        $socio = Socio::factory()->create([
            'associazione_id' => $id,
            'numero_socio' => $numeri->prossimoNumeroSocio($id),
            'nome' => 'Maria Vittoria',
            'cognome' => 'Mobile Con Un Cognome Lungo',
            'email' => self::SOCIO_EMAIL,
            'stato' => Socio::STATO_ATTIVO,
            'privacy_consenso' => true,
            // Cast 'hashed' sul model: password in chiaro
            'password_hash' => self::SOCIO_PASSWORD,
        ]);

        Tessera::factory()->create([
            'associazione_id' => $id,
            'socio_id' => $socio->id,
            'numero_tessera' => $numeri->prossimoNumeroTessera($id),
            'anno_validita' => now()->year,
            'data_emissione' => now()->toDateString(),
            'data_scadenza' => now()->endOfYear()->toDateString(),
            'stato' => Tessera::STATO_ATTIVA,
        ]);

        // Modalità ASD/SSD: affiliazione (configurazione) e tesseramento sportivo (tab Sport, elenco)
        $affiliazione = AffiliazioneSportiva::create([
            'associazione_id' => $id,
            'tipo' => 'eps',
            'nome' => 'Ente di promozione sportiva con un nome piuttosto lungo',
            'sigla' => 'EPS',
            'codice_affiliazione' => 'E2E-0001',
            'attiva' => true,
        ]);
        TesseramentoSportivo::create([
            'associazione_id' => $id,
            'socio_id' => $socio->id,
            'affiliazione_id' => $affiliazione->id,
            'ente_nome' => $affiliazione->etichetta(),
            'numero_tessera' => 'E2E-123456',
            'disciplina' => 'Pallavolo',
            'qualifica_sportiva' => 'atleta',
            'agonista' => true,
            'stagione' => AnnoSociale::per($tenant)->corrente(),
        ]);

        $this->preparaCorsi($tenant, $socio);
        $this->preparaSpazi($tenant, $socio);
        $this->preparaIstruttori($tenant, $socio);
        $this->preparaSquadre($tenant, $socio);
        $this->preparaAbilitazioni($tenant, $socio);
        $this->preparaInfortuni($tenant);
        $this->preparaBeneficiari($tenant);
        $this->preparaLotteria($tenant);
        $this->preparaModulo($tenant);
        $this->preparaDisegnoTessera($tenant);
        $this->preparaModelloEsportazione($tenant);
        $this->preparaVolontariato($tenant);

        Quota::factory()->create([
            'associazione_id' => $id,
            'socio_id' => $socio->id,
            'anno' => now()->year,
            'stato' => Quota::STATO_DA_PAGARE,
        ]);

        $evento = Evento::factory()->create([
            'associazione_id' => $id,
            'titolo' => 'Serata mobile con un titolo piuttosto lungo per la prova a 390 px',
            'data_evento' => now()->addDays(14)->setTime(21, 0),
            'stato_pubblicazione' => 'pubblicato',
        ]);

        // Due occorrenze di una serie ricorrente (pagina eventi/{evento}/serie)
        $serie = (string) Str::uuid();
        foreach ([21, 28] as $giorni) {
            Evento::factory()->create([
                'associazione_id' => $id,
                'titolo' => 'Corso settimanale mobile',
                'data_evento' => now()->addDays($giorni)->setTime(18, 0),
                'stato_pubblicazione' => 'pubblicato',
                'serie_id' => $serie,
            ]);
        }

        $account = Account::withoutGlobalScopes()->where('email', self::ACCOUNT_EMAIL)->first();
        if ($account !== null) {
            // Account collegato al socio: pagine tessera e modifica dati
            $account->forceFill(['socio_id' => $socio->id])->save();

            Prenotazione::factory()->create([
                'associazione_id' => $id,
                'evento_id' => $evento->id,
                'account_id' => $account->id,
            ]);
        }

        $riunione = Riunione::factory()->create(['associazione_id' => $id]);
        Elezione::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'riunione_id' => $riunione->id,
            'organo' => 'direttivo',
            'posti' => 5,
            'max_preferenze' => 3,
            'candidature_dal' => now()->toDateString(),
            'candidature_al' => now()->addDays(10)->toDateString(),
            'stato' => Elezione::STATO_CANDIDATURE,
        ]);

        // Messaggio dalla rubrica soci al socio mobile (pagina "segnala")
        $mittente = Socio::factory()->create([
            'associazione_id' => $id,
            'numero_socio' => $numeri->prossimoNumeroSocio($id),
            'stato' => Socio::STATO_ATTIVO,
        ]);
        RubricaContatto::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'mittente_socio_id' => $mittente->id,
            'destinatario_socio_id' => $socio->id,
            'oggetto' => 'Richiesta di informazioni',
        ]);
        Progetto::factory()->create(['associazione_id' => $id]);
        Turno::factory()->create(['associazione_id' => $id]);
        Annuncio::factory()->create(['associazione_id' => $id]);
        Sondaggio::factory()->create(['associazione_id' => $id]);

        $spazio = DiscussioneSpazio::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'nome' => 'Spazio mobile',
            'accesso' => 'tutti',
        ]);
        Discussione::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'spazio_id' => $spazio->id,
            'socio_id' => $socio->id,
            'titolo' => 'Discussione mobile',
            'ultima_attivita_at' => now(),
        ]);

        Proposta::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'socio_id' => $socio->id,
            'titolo' => 'Proposta mobile',
            'testo' => 'Testo della proposta usata dalla prova a 390 px.',
            'categoria' => 'attivita',
            'destinatario' => 'direttivo',
            'stato' => Proposta::STATO_PUBBLICATA,
            'pubblicata_at' => now(),
            'riunione_id' => null,
        ]);

        $pagina = ManualePagina::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'sezione' => 'Segreteria',
            'titolo' => 'Procedura mobile',
            'contenuto' => 'Contenuto della procedura.',
            'passi' => ['Primo passo', 'Secondo passo'],
            'visibilita' => 'soci',
        ]);
        $admin = Utente::query()->where('associazione_id', $id)->first();
        ManualeEsecuzione::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'pagina_id' => $pagina->id,
            'titolo' => 'Esecuzione mobile',
            'avviata_da' => $admin?->id,
        ]);

        EmailLog::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'socio_id' => $socio->id,
            'to_email' => self::SOCIO_EMAIL,
            'to_name' => 'Maria Vittoria Mobile',
            'subject' => 'Comunicazione di prova',
            'body_html' => '<p>Corpo della email di prova.</p>',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now(),
        ]);

        ComunicazioneProgrammata::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'tipo' => ComunicazioneProgrammata::TIPO_COMUNICAZIONE,
            'oggetto' => 'Avviso programmato per tutti i soci dell\'associazione',
            'corpo_html' => '<p>Ciao {NOME}</p>',
            'invia_dal' => now()->addMonth(),
        ]);

        Lettera::withoutGlobalScopes()->create(['associazione_id' => $id, 'oggetto' => 'Sollecito della quota associativa di quest\'anno', 'testo' => 'Gentile socio, la quota risulta ancora da versare.'])
            ->destinatari()->create(['associazione_id' => $id, 'socio_id' => $socio->id, 'importo' => 25]);

        BilancioSociale::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'anno' => now()->year - 1,
            'stato' => BilancioSociale::STATO_BOZZA,
        ]);

        // Cinque per mille con accantonamento e una spesa: la pagina mostra
        // tutte le colonne e il modulo per imputarne un'altra
        $contributo = ContributoCinquePerMille::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'anno_finanziario' => now()->year - 1,
            'importo' => 21000,
            'data_percezione' => today()->subMonth(),
            'accantonamento' => 5000,
        ]);
        $uscita = Movimento::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'tipo' => Movimento::TIPO_USCITA,
            'importo' => 900,
            'data' => today()->subWeek(),
            'descrizione' => 'Affitto della sede per le attività sociali del trimestre',
            'metodo' => 'bonifico',
        ]);
        $contributo->spese()->create([
            'associazione_id' => $id,
            'movimento_id' => $uscita->id,
            'macrovoce' => '2',
            'importo' => 600,
        ]);

        // Adempimenti
        VolontarioRegistro::withoutGlobalScopes()->create(['associazione_id' => $id, 'numero' => 1, 'socio_id' => $socio->id, 'nome' => 'Mobile', 'cognome' => 'Socio', 'nato_a' => 'Bologna', 'nato_il' => '1980-01-01', 'residenza' => 'Via Emilia 1, Bologna', 'iniziato_il' => today()->subMonth()]);
        PraticaRegistro::withoutGlobalScopes()->create(['associazione_id' => $id, 'tipo' => 'sport', 'evento_il' => today()->subYear()->endOfYear()]);
        TrattamentoDati::withoutGlobalScopes()->create(['associazione_id' => $id] + TrattamentoDati::TIPICI[0]);
        RichiestaInteressato::withoutGlobalScopes()->create(['associazione_id' => $id, 'tipo' => 'accesso', 'richiedente' => 'Persona con un nome piuttosto lungo', 'ricevuta_il' => today()->subDays(5)]);
        RichiestaConsultazione::withoutGlobalScopes()->create(['associazione_id' => $id, 'socio_id' => $socio->id, 'richiedente' => 'Socio Mobile', 'libro' => 'assemblee', 'dettagli' => 'Le assemblee degli ultimi due anni', 'entro_il' => today()->addDays(10)]);
        $segreteria = RichiestaSegreteria::withoutGlobalScopes()->create(['associazione_id' => $id, 'socio_id' => $socio->id, 'richiedente' => 'Socio Mobile', 'argomento' => 'documenti', 'oggetto' => 'Certificato per la palestra comunale', 'ultimo_messaggio_il' => now()]);
        $tenant->impostazioni(AppuntamentiSettings::class)->aggiorna(['attivi' => true, 'massimo' => 2, 'istruzioni' => 'Porta un documento e la tessera.']);
        FasciaAppuntamento::withoutGlobalScopes()->create(['associazione_id' => $id, 'giorno' => 2, 'dalle' => '16:00', 'alle' => '18:00', 'durata' => 20]);
        Appuntamento::withoutGlobalScopes()->create(['associazione_id' => $id, 'socio_id' => $socio->id, 'inizio' => now()->addWeek()->setTime(16, 0), 'fine' => now()->addWeek()->setTime(16, 20), 'motivo' => 'Ritiro della tessera e firma dei documenti']);
        $tenant->impostazioni(VitaSocialeSettings::class)->aggiorna(['soci_lontani' => true]);
        $consegne = PassaggioConsegne::withoutGlobalScopes()->create(['associazione_id' => $id, 'persona' => 'Socio Mobile', 'incarico' => 'Tesoriere', 'data' => now()]);
        VocePassaggioConsegne::withoutGlobalScopes()->create(['associazione_id' => $id, 'passaggio_id' => $consegne->id, 'tipo' => VocePassaggioConsegne::ALTRO, 'titolo' => 'Chiavi, timbri, libri sociali e documenti su carta']);
        MessaggioSegreteria::withoutGlobalScopes()->create(['associazione_id' => $id, 'richiesta_id' => $segreteria->id, 'dalla_segreteria' => false, 'autore' => 'Socio Mobile', 'testo' => 'Mi serve una dichiarazione di iscrizione per la palestra.']);
        VersioneTesto::withoutGlobalScopes()->create(['associazione_id' => $id, 'tipo' => 'regolamento', 'numero' => 1, 'titolo' => 'Regolamento interno', 'testo' => '<p>Le regole della sede e delle attività.</p>', 'valida_dal' => today(), 'chiedi_presa_visione' => true, 'pubblicata_at' => now()]);
        ViolazioneDati::withoutGlobalScopes()->create(['associazione_id' => $id, 'scoperta_il' => now()->subHour(), 'descrizione' => 'Email inviata al destinatario sbagliato', 'dati_coinvolti' => 'Nomi ed email', 'rischio' => 'probabile']);
        Bando::withoutGlobalScopes()->create(['associazione_id' => $id, 'titolo' => 'Bando per le attività di quartiere', 'ente' => 'Comune', 'stato' => 'vinto', 'importo_assegnato' => 5000, 'spese_dal' => today()->subMonths(3), 'spese_al' => today()->addMonths(3), 'voci' => [['nome' => 'Materiali', 'importo' => 1500]]]);
        ResponsabileSafeguarding::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Responsabile Mobile', 'email' => 'safeguarding@example.com', 'nominato_il' => today()->subMonth()]);

        ApiKey::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Sito web', 'api_key' => bin2hex(random_bytes(32)), 'permessi' => ['soci:read'], 'attiva' => true]);
        WebhookUscita::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Automazioni', 'url' => 'https://example.com/webhook', 'segreto' => 'prova', 'eventi' => ['quota.pagata'], 'attivo' => false]);
        $azioneEsterna = AzioneEsterna::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Stampa le buste per la spedizione', 'icona' => 'bi-printer', 'posizioni' => ['menu'], 'url' => 'https://example.com/azione', 'segreto' => 'prova', 'attivo' => false]);
        AzioneEsternaChiamata::withoutGlobalScopes()->create([
            // La pagina dell'esito si apre solo a chi ha premuto il pulsante
            'associazione_id' => $id, 'azione_id' => $azioneEsterna->id, 'utente_id' => Utente::query()->where('email', 'admin-e2e@example.com')->value('id'),
            'azione_nome' => $azioneEsterna->nome, 'origine' => 'elenco', 'numero_soci' => 12, 'stato' => 'fallita', 'codice_http' => 500, 'errore' => 'Il server ha risposto 500.',
            'gettone_hash' => hash('sha256', $azioneEsterna->id), 'gettone_scade_il' => now(),
        ]);

        // Servizi ai soci
        Convenzione::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Libreria del centro storico', 'vantaggio' => '10% di sconto sui libri', 'sul_sito' => true]);
        $maglia = ArticoloMateriale::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Maglia da gara', 'taglie' => ['S' => 10, 'M' => 20]]);
        ConsegnaMateriale::withoutGlobalScopes()->create(['associazione_id' => $id, 'articolo_id' => $maglia->id, 'socio_id' => $socio->id]);
        $daFirmare = RichiestaFirma::withoutGlobalScopes()->create(['associazione_id' => $id, 'titolo' => 'Regolamento interno aggiornato', 'impronta' => hash('sha256', ''), 'scade_il' => today()->addMonth()]);
        FirmaDocumento::withoutGlobalScopes()->create(['associazione_id' => $id, 'richiesta_id' => $daFirmare->id, 'socio_id' => $socio->id]);

        Conto::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Conto corrente della sede principale', 'tipo' => 'banca', 'iban' => 'IT60X0542811101000000123456', 'metodi' => 'bonifico', 'saldo_iniziale' => 1200, 'saldo_dal' => today()->startOfYear()]);
        MovimentoRicorrente::withoutGlobalScopes()->create(['associazione_id' => $id, 'tipo' => 'uscita', 'descrizione' => 'Affitto della sala prove in via dei Mille', 'importo' => 350, 'metodo' => 'bonifico', 'ogni_mesi' => 1, 'giorno' => 31, 'prossima' => today()->addMonthNoOverflow()->endOfMonth()->toDateString()]);

        // Raccolta fondi, rimborso, distinta SEPA e donazione ricorrente
        RaccoltaFondi::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Cena di beneficenza di Natale', 'dal' => today()->subDays(20), 'al' => today()->addDays(20), 'pubblica' => true, 'testo' => 'Il ricavato paga il riscaldamento della sala prove.', 'obiettivo' => 1500]);
        RimborsoSpese::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'socio_id' => $socio->id,
            'descrizione' => 'Trasporto dei pacchi alimentari',
            'voci' => [['data' => today()->subDay()->toDateString(), 'descrizione' => 'Biglietto del treno andata e ritorno', 'importo' => 24.5, 'autocertificata' => false]],
            'totale' => 24.5,
        ]);
        $mandato = MandatoSepa::withoutGlobalScopes()->create(['associazione_id' => $id, 'socio_id' => $socio->id, 'intestatario' => 'Socio Mobile', 'iban' => 'IT60X0542811101000000123456', 'riferimento' => 'M260101MOBILE', 'firmato_il' => today()->subMonth()]);
        DistintaSepa::withoutGlobalScopes()->create(['associazione_id' => $id, 'addebito_il' => today(), 'messaggio' => 'GAMOBILE0001', 'totale' => 30])
            ->addebiti()->create(['associazione_id' => $id, 'mandato_id' => $mandato->id, 'importo' => 30, 'descrizione' => 'Quota associativa del socio con la descrizione lunga']);
        DistintaBonifici::withoutGlobalScopes()->create(['associazione_id' => $id, 'iban' => 'IT60X0542811101000000123456', 'esecuzione_il' => today(), 'messaggio' => 'GAMOBILE0002', 'totale' => 80])
            ->bonifici()->create(['associazione_id' => $id, 'beneficiario' => 'Tipografia del centro storico S.r.l.', 'iban' => 'IT60X0542811101000000123456', 'importo' => 80, 'causale' => 'Fattura 12/2026 con una causale piuttosto lunga']);
        DonazioneRicorrente::withoutGlobalScopes()->create(['associazione_id' => $id, 'donatore_nome' => 'Sostenitore', 'donatore_email' => 'sostenitore-mobile@example.com', 'importo' => 10, 'stato' => DonazioneRicorrente::STATO_ATTIVA]);

        // Fattura in bozza: la pagina di modifica si apre solo da bozza
        FatturaEmessa::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'contatto_esterno_id' => ContattoEsterno::withoutGlobalScopes()->create(['associazione_id' => $id, 'tipo' => 'sponsor', 'nome' => 'Sponsor mobile con una ragione sociale piuttosto lunga S.r.l.'])->id,
            'data' => today(),
            'righe' => [['descrizione' => 'Sponsorizzazione del torneo estivo', 'quantita' => '1.00', 'prezzo' => '1500.00', 'totale' => '1500.00']],
            'aliquota_iva' => 22,
            'imponibile' => 1500,
            'imposta' => 330,
            'totale' => 1830,
        ]);

        // Operatore a cui si può azzerare il doppio fattore
        Utente::query()->firstOrCreate(['email' => 'operatore-mobile@example.com'], [
            'associazione_id' => $id, 'nome' => 'Olga', 'cognome' => 'Operatrice', 'password_hash' => Str::password(24),
            'ruolo' => Utente::RUOLO_OPERATORE, 'attivo' => true,
        ])->forceFill(['two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();

        // Import soci "in corso" dell'admin delle fixture: pagina di
        // avanzamento (solo per chi l'ha avviato) e dettaglio nello storico.
        // Il file non esiste: il blocco chiesto dalla pagina fallisce, l'import
        // resta in corso e la pagina mostra l'avviso di errore.
        $adminE2e = Utente::query()->where('email', 'admin-e2e@example.com')->first();
        $importazione = Importazione::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'utente_id' => $adminE2e?->id,
            'tipo' => Importazione::TIPO_SOCI,
            'stato' => Importazione::STATO_IN_CORSO,
            'nome_file' => 'soci-mobile-con-un-nome-di-file-lungo.csv',
            'intestazioni' => ['nome', 'cognome', 'email'],
            'righe_lette' => 40,
            'create' => 35,
            'scartate' => 5,
        ]);
        $importazione->forceFill([
            'percorso_file' => 'import-soci/e2e-mobile-inesistente.csv',
            'formato_file' => 'Csv',
            'riga_successiva' => 42,
            'righe_totali' => 120,
        ])->save();
        ImportazioneErrore::query()->create([
            'importazione_id' => $importazione->id,
            'riga' => 7,
            'colonna' => 'email',
            'motivo' => 'Email non valida',
            'valore' => 'mario.rossi@@example',
        ]);

        // Scheda attrezzatura: nella suite completa la crea la spec 17, così
        // la spec 21 regge anche da sola
        Attrezzatura::factory()->create(['associazione_id' => $id]);
        // La pagina prende la prima per id: controllo e intervento vanno su quella
        $attrezzatura = Attrezzatura::withoutGlobalScopes()->where('associazione_id', $id)->orderBy('id')->firstOrFail();
        // La stessa è anche un mezzo, con un viaggio finito e uno aperto
        $attrezzatura->update(['mezzo' => true, 'targa' => 'E2E'.random_int(10000, 99999), 'chilometri' => 120480, 'quantita' => 1]);
        $gioco = Attrezzatura::withoutGlobalScopes()->create(['associazione_id' => $id, 'nome' => 'Gioco da tavolo con un titolo piuttosto lungo', 'categoria' => 'Giochi', 'descrizione' => 'Da due a sei giocatori.', 'quantita' => 2]);
        RichiestaPrestito::withoutGlobalScopes()->create(['associazione_id' => $id, 'attrezzatura_id' => $gioco->id, 'socio_id' => $socio->id, 'nota' => 'Mi serve per la serata di sabato.']);
        $tenant->impostazioni(PrestitiSettings::class)->aggiorna(['attivi' => true, 'categorie' => ['Giochi']]);
        $attrezzatura->viaggi()->create(['associazione_id' => $id, 'autista' => 'Autista e2e con un nome lungo', 'motivo' => 'Trasporto del materiale per la festa di quartiere', 'partito_il' => now()->subDay(), 'km_partenza' => 120400, 'rientrato_il' => now()->subDay()->addHours(3), 'km_rientro' => 120480]);
        $attrezzatura->viaggi()->create(['associazione_id' => $id, 'autista' => 'Autista e2e', 'motivo' => 'Consegne', 'partito_il' => now()->subHour(), 'km_partenza' => 120480]);
        $controllo = $attrezzatura->controlli()->create(['associazione_id' => $id, 'tipo' => 'Controllo mobile con un nome piuttosto lungo', 'ogni_mesi' => 12, 'prossima_data' => now()->addMonth()->toDateString(), 'fornitore' => 'Officina e2e', 'costo_previsto' => 80]);
        $attrezzatura->interventi()->create(['associazione_id' => $id, 'controllo_id' => $controllo->id, 'descrizione' => $controllo->tipo, 'data' => now()->subYear()->toDateString(), 'costo' => 75.5, 'nota' => 'Sostituite le piastre, tutto regolare.', 'registrato_da' => 'Admin E2E']);
        RevisioneInventario::withoutGlobalScopes()->create([
            'associazione_id' => $id,
            'nome' => 'Revisione mobile di fine anno del magazzino',
            'stato' => RevisioneInventario::STATO_APERTA,
            'aperta_da' => $adminE2e?->id,
        ]);
    }

    /** Uno spazio prenotabile dai soci, con una prenotazione del socio da pagare. */
    private function preparaModulo(Associazione $tenant): void
    {
        $modulo = ModuloOnline::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'titolo' => 'Modulo e2e di adesione alla gita con un titolo lungo'], [
            'accesso' => ModuloOnline::PUBBLICO, 'pubblicato' => true, 'informativa' => 'I dati servono a organizzare la gita.', 'giorni_conservazione' => 365,
            'campi' => array_map(fn (string $tipo, string $nome): array => ['id' => 'c'.substr(md5($tipo), 0, 8), 'etichetta' => $nome, 'tipo' => $tipo, 'opzioni' => $tipo === 'select' ? ['Sì', 'No'] : [], 'obbligatorio' => false, 'aiuto' => null], array_keys(ModuloOnline::TIPI), ModuloOnline::TIPI),
        ]);
        if (! $modulo->risposte()->withoutGlobalScopes()->exists()) {
            $modulo->risposte()->create(['associazione_id' => $tenant->id, 'elimina_il' => now()->addYear(), 'informativa' => $modulo->informativa, 'dati' => ['c0000000a' => ['etichetta' => 'Email', 'tipo' => 'email', 'valore' => 'una.persona.con.indirizzo.lungo@example.com']]]);
        }
    }

    /** Modello con una bozza, per aprire l'editor della tessera: le tessere restano classiche. */
    private function preparaDisegnoTessera(Associazione $tenant): void
    {
        TesseraTemplate::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'tipo_socio_id' => null], [
            'titolo' => 'Tessera e2e con un titolo piuttosto lungo', 'contenuto' => 'Tessera {NUMERO_TESSERA}', 'attivo' => true,
            'disegno_bozza' => ['fronte' => DisposizioniTessera::tutte()['classica']['fronte'], 'retro' => null],
        ]);
    }

    private function preparaModelloEsportazione(Associazione $tenant): void
    {
        ModelloEsportazione::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'nome' => 'Tesseramento e2e per un ente con un nome lungo'], [
            'colonne' => [
                ['campo' => 'codice_fiscale', 'intestazione' => 'CODICE_FISCALE_DEL_TESSERATO', 'valore' => null],
                ['campo' => 'cognome', 'intestazione' => 'Cognome', 'valore' => null],
                ['campo' => 'fisso', 'intestazione' => 'Codice della società', 'valore' => 'ASD-0001'],
            ],
        ]);
    }

    private function preparaVolontariato(Associazione $tenant): void
    {
        $posizione = Mansione::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'nome' => 'Accoglienza e2e agli eventi con un nome lungo'], ['pubblica' => true, 'impegno' => 'Due sere al mese', 'cosa_serve' => 'Pazienza e un sorriso']);
        CandidaturaVolontario::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'email' => 'una.persona.con.indirizzo.lungo@example.com'], [
            'mansione_id' => $posizione->id, 'posizione' => $posizione->nome, 'nome' => 'Maria Vittoria', 'cognome' => 'Mobile Con Un Cognome Lungo', 'data_nascita' => '1990-01-01',
        ]);
    }

    private function preparaLotteria(Associazione $tenant): void
    {
        ManifestazioneSorte::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'nome' => 'Lotteria e2e di primavera con un nome lungo'], [
            'tipo' => ManifestazioneSorte::TOMBOLA, 'estrazione_il' => now()->addDays(20)->setTime(21, 0), 'luogo' => 'Piazza del mercato', 'comune' => 'Comune di prova',
            'premi' => [['descrizione' => 'Cesto di prodotti locali', 'valore' => 80]], 'blocchetti' => [['dal' => 1, 'al' => 50, 'a_chi' => 'Banco soci', 'resi' => 5]],
        ]);
    }

    private function preparaInfortuni(Associazione $tenant): void
    {
        if (! Sinistro::withoutGlobalScopes()->where('associazione_id', $tenant->id)->exists()) {
            Sinistro::create(['associazione_id' => $tenant->id, 'accaduto_il' => now()->subDays(2)->setTime(18, 30), 'registrato_da' => 'E2E', 'denuncia_entro' => today()->addDay(),
                'dati' => ['persona' => 'Persona di prova con un nome lungo', 'ruolo' => 'pubblico', 'luogo' => 'Palestra comunale', 'descrizione' => 'Caduta durante la prova.', 'copertura' => 'Polizza del tesseramento']]);
        }
    }

    private function preparaBeneficiari(Associazione $tenant): void
    {
        $tenant->impostazioni(BeneficiariSettings::class)->aggiorna(['attivo' => true, 'solo_codice' => false]);
        if (Beneficiario::withoutGlobalScopes()->where('associazione_id', $tenant->id)->exists()) {
            return;
        }
        $scheda = Beneficiario::create(['associazione_id' => $tenant->id, 'codice' => 'B-0001', 'tipo' => 'nucleo', 'componenti' => 4, 'informativa_il' => today(), 'dati' => ['nome' => 'Nucleo di prova con un nome lungo', 'recapito' => '3330000000']]);
        $scheda->nuovaTessera();
        $tipo = TipoServizio::create(['associazione_id' => $tenant->id, 'nome' => 'Pacco alimentare', 'unita' => 'pacchi']);
        Intervento::create(['associazione_id' => $tenant->id, 'beneficiario_id' => $scheda->id, 'tipo_servizio_id' => $tipo->id, 'data' => today(), 'quantita' => 2]);
    }

    private function preparaAbilitazioni(Associazione $tenant, Socio $socio): void
    {
        $tipo = TipoAbilitazione::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'nome' => 'Uso del defibrillatore semiautomatico'], ['durata_mesi' => 24, 'riservata' => false]);
        Abilitazione::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'tipo_id' => $tipo->id, 'socio_id' => $socio->id], [
            'conseguita_il' => today()->subMonths(23), 'scade_il' => today()->addMonth(), 'ente' => 'Ente di formazione e2e', 'registrata_da' => 'E2E',
        ]);
    }

    private function preparaSquadre(Associazione $tenant, Socio $socio): void
    {
        $squadra = Squadra::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'nome' => 'Squadra e2e Under 14']);
        SquadraMembro::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'squadra_id' => $squadra->id, 'socio_id' => $socio->id], ['ruolo' => SquadraMembro::ALLENATORE]);
        $gara = Convocazione::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'squadra_id' => $squadra->id, 'titolo' => 'Trofeo e2e con un titolo piuttosto lungo'], [
            'luogo' => 'Palestra comunale', 'inizio' => now()->addDays(5)->setTime(10, 0), 'rispondi_entro' => today()->addDays(4), 'creata_da' => 'E2E',
        ]);
        Convocato::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'convocazione_id' => $gara->id, 'socio_id' => $socio->id]);
        $tenant->impostazioni(VitaSocialeSettings::class)->aggiorna(['passaggi' => true]);
        PassaggioAuto::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'convocazione_id' => $gara->id, 'socio_id' => $socio->id], [
            'posti' => 3, 'partenza' => 'Parcheggio della stazione, lato piazza', 'nota' => 'Parto alle otto e mezza', 'telefono' => '333 1234567',
        ]);
    }

    private function preparaSpazi(Associazione $tenant, Socio $socio): void
    {
        $spazio = Spazio::withoutGlobalScopes()->firstOrCreate(['associazione_id' => $tenant->id, 'nome' => 'Campo da pallavolo coperto con un nome lungo'], [
            'attivo' => true, 'prenotabile_soci' => true, 'soci_dalle' => '09:00', 'soci_alle' => '21:00', 'soci_tariffa' => 12, 'soci_max_settimana' => 3,
        ]);
        PrenotazioneSpazio::withoutGlobalScopes()->firstOrCreate(['spazio_id' => $spazio->id, 'socio_id' => $socio->id], [
            'associazione_id' => $tenant->id, 'titolo' => 'Prenotazione di un socio', 'dal' => now()->addDays(3)->setTime(18, 0), 'al' => now()->addDays(3)->setTime(19, 0), 'importo' => 12,
        ]);
    }

    /**
     * Modalità ASD/SSD, fase 3: corso con una lezione e l'iscrizione del
     * socio, piano carnet e carnet con un ingresso scalato (pagine corsi,
     * carnet e tab Sport). Idempotente sul nome del corso, anche per i
     * tenant e2e preparati prima della fase 3.
     */
    private function preparaCorsi(Associazione $tenant, Socio $socio): void
    {
        $nome = 'Corso di pallavolo e2e con un nome piuttosto lungo';
        // Corsi sul sito e aperti alle iscrizioni online, anche per i tenant già preparati
        $aperti = ['sul_sito' => true, 'iscrizioni_online' => true];
        if (Corso::withoutGlobalScopes()->where('associazione_id', $tenant->id)->where('nome', $nome)->update($aperti) > 0) {
            return;
        }

        $corso = Corso::create($aperti + [
            'associazione_id' => $tenant->id,
            'nome' => $nome,
            'disciplina' => 'Pallavolo',
            'stagione' => AnnoSociale::per($tenant)->corrente(),
            'capienza' => 20,
            'stato' => Corso::STATO_ATTIVO,
        ]);
        $lezione = Evento::factory()->create([
            'associazione_id' => $tenant->id,
            'corso_id' => $corso->id,
            'titolo' => $nome,
            'data_evento' => now()->addDays(3)->setTime(18, 0),
            'stato_pubblicazione' => 'pubblicato',
            'solo_soci' => true,
            'iscrizioni_aperte' => false,
        ]);
        $piano = PianoAbbonamento::create([
            'associazione_id' => $tenant->id,
            'corso_id' => $corso->id,
            'nome' => '10 ingressi',
            'tipo' => PianoAbbonamento::TIPO_CARNET,
            'ingressi' => 10,
            'validita_giorni' => 90,
            'prezzo' => 80,
        ]);
        IscrizioneCorso::create([
            'associazione_id' => $tenant->id,
            'corso_id' => $corso->id,
            'socio_id' => $socio->id,
            'piano_id' => $piano->id,
            'data_iscrizione' => today()->toDateString(),
        ]);
        $carnet = Carnet::create([
            'associazione_id' => $tenant->id,
            'socio_id' => $socio->id,
            'piano_id' => $piano->id,
            'corso_id' => $corso->id,
            'nome' => $piano->nome,
            'ingressi_totali' => 10,
            'ingressi_residui' => 9,
            'data_acquisto' => today()->toDateString(),
            'data_scadenza' => today()->addDays(89)->toDateString(),
        ]);
        CarnetMovimento::create(['associazione_id' => $tenant->id, 'carnet_id' => $carnet->id, 'tipo' => CarnetMovimento::TIPO_RICARICA, 'quantita' => 10, 'nota' => 'Acquisto']);
        CarnetMovimento::create(['associazione_id' => $tenant->id, 'carnet_id' => $carnet->id, 'tipo' => CarnetMovimento::TIPO_SCALO, 'quantita' => -1, 'evento_id' => $lezione->id]);
    }

    /**
     * Modalità ASD/SSD, fase 4: istruttore (il socio e2e) assegnato al corso
     * e2e, con una lezione svolta registrata e liquidata in un compenso
     * (pagine istruttori e compensi). Idempotente sul cognome
     * dell'istruttore, anche per i tenant e2e preparati prima della fase 4.
     */
    private function preparaIstruttori(Associazione $tenant, Socio $socio): void
    {
        $cognome = 'Istruttore e2e con un cognome piuttosto lungo';
        if (Istruttore::withoutGlobalScopes()->where('associazione_id', $tenant->id)->where('cognome', $cognome)->exists()) {
            return;
        }

        $corso = Corso::withoutGlobalScopes()->where('associazione_id', $tenant->id)->orderBy('created_at')->first();
        $istruttore = Istruttore::create([
            'associazione_id' => $tenant->id,
            'socio_id' => $socio->id,
            'nome' => 'Mario',
            'cognome' => $cognome,
            'qualifica' => 'Allenatore di primo livello',
            'tipo_compenso' => Istruttore::COMPENSO_ORARIO,
            'tariffa_oraria' => 18.5,
        ]);
        $istruttore->forceFill(['vede_schede_minori' => true])->save();
        if ($corso === null) {
            return;
        }

        CorsoIstruttore::create(['associazione_id' => $tenant->id, 'corso_id' => $corso->id, 'istruttore_id' => $istruttore->id]);
        $inizio = now()->subDays(7)->setTime(18, 0);
        $lezione = Evento::factory()->create([
            'associazione_id' => $tenant->id,
            'corso_id' => $corso->id,
            'istruttore_id' => $istruttore->id,
            'titolo' => $corso->nome,
            'data_evento' => $inizio,
            'data_fine' => $inizio->copy()->addMinutes(90),
            'stato_pubblicazione' => 'pubblicato',
            'solo_soci' => true,
            'iscrizioni_aperte' => false,
        ]);
        $compenso = CompensoIstruttore::create([
            'associazione_id' => $tenant->id,
            'istruttore_id' => $istruttore->id,
            'periodo_dal' => $inizio->copy()->startOfMonth()->toDateString(),
            'periodo_al' => $inizio->toDateString(),
            'ore_totali' => 1.5,
            'importo_ore' => 27.75,
            'importo_totale' => 27.75,
        ]);
        OraIstruttore::create([
            'associazione_id' => $tenant->id,
            'istruttore_id' => $istruttore->id,
            'corso_id' => $corso->id,
            'evento_id' => $lezione->id,
            'data' => $inizio->toDateString(),
            'ore' => 1.5,
            'tariffa_applicata' => 18.5,
            'importo' => 27.75,
            'origine' => OraIstruttore::ORIGINE_LEZIONE,
            'compenso_id' => $compenso->id,
        ]);
    }
}
