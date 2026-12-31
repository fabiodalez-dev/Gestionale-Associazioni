<?php

namespace App\Services\RegistroAttivita;

use App\Models\Abilitazione;
use App\Models\Account;
use App\Models\AddebitoSepa;
use App\Models\Adempimento;
use App\Models\AdempimentoAnno;
use App\Models\AffiliazioneSportiva;
use App\Models\Annuncio;
use App\Models\ApiKey;
use App\Models\Appuntamento;
use App\Models\ArticoloMateriale;
use App\Models\Associazione;
use App\Models\AttestatoPartecipazione;
use App\Models\AttivitaAdmin;
use App\Models\Attrezzatura;
use App\Models\AzioneEsterna;
use App\Models\Bando;
use App\Models\Beneficiario;
use App\Models\BilancioSociale;
use App\Models\Bonifico;
use App\Models\CampoPersonalizzato;
use App\Models\Candidatura;
use App\Models\CandidaturaVolontario;
use App\Models\Carica;
use App\Models\Carnet;
use App\Models\CategoriaMovimento;
use App\Models\CategoriaSocio;
use App\Models\Cessazione;
use App\Models\Chiusura;
use App\Models\CompensoIstruttore;
use App\Models\ComunicazioneProgrammata;
use App\Models\ConflittoRiunione;
use App\Models\ConsegnaMateriale;
use App\Models\ContaCassa;
use App\Models\ContattoEsterno;
use App\Models\Conto;
use App\Models\ContributoCinquePerMille;
use App\Models\ControlloAttrezzatura;
use App\Models\Convenzione;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\DelegaRiunione;
use App\Models\DichiarazioneInteressi;
use App\Models\Discussione;
use App\Models\DiscussioneMessaggio;
use App\Models\DiscussioneProfilo;
use App\Models\DiscussioneSpazio;
use App\Models\DistintaBonifici;
use App\Models\DistintaSepa;
use App\Models\Documento;
use App\Models\DocumentoSafeguarding;
use App\Models\DocumentoSocio;
use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\ElencoTrasparenza;
use App\Models\Elezione;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\EmailTemplate;
use App\Models\Esercizio;
use App\Models\Esportazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\FasciaAppuntamento;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\FirmaDocumento;
use App\Models\FirmaModulo;
use App\Models\Giroconto;
use App\Models\GruppoDinamico;
use App\Models\IndicatoreProgetto;
use App\Models\InterventoAttrezzatura;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\Lettera;
use App\Models\MandatoSepa;
use App\Models\ManifestazioneSorte;
use App\Models\Mansione;
use App\Models\ManualeEsecuzione;
use App\Models\ManualePagina;
use App\Models\MilestoneProgetto;
use App\Models\ModelloDelibera;
use App\Models\ModelloEsportazione;
use App\Models\ModuloOnline;
use App\Models\Movimento;
use App\Models\MovimentoRicorrente;
use App\Models\NewsletterInviata;
use App\Models\NotaSocio;
use App\Models\Nucleo;
use App\Models\OpportunitaCrm;
use App\Models\OraIstruttore;
use App\Models\PassaggioAuto;
use App\Models\PassaggioConsegne;
use App\Models\PaymentGatewaySetting;
use App\Models\PeriodoCorso;
use App\Models\PianoAbbonamento;
use App\Models\PolizzaVolontari;
use App\Models\PostoAuto;
use App\Models\PraticaRegistro;
use App\Models\Prenotazione;
use App\Models\PrenotazioneSpazio;
use App\Models\PrestitoAttrezzatura;
use App\Models\Progetto;
use App\Models\Proposta;
use App\Models\PropostaMovimento;
use App\Models\PropostaOre;
use App\Models\Quota;
use App\Models\RaccoltaFondi;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\RegolaConservazione;
use App\Models\RendicontoCassa;
use App\Models\ResponsabileSafeguarding;
use App\Models\Ricevuta;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaFirma;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaModificaDati;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaRecesso;
use App\Models\RichiestaSegreteria;
use App\Models\RiduzioneQuota;
use App\Models\RigaBanca;
use App\Models\RilevazioneIndicatore;
use App\Models\RimborsoPrenotazione;
use App\Models\RimborsoSpese;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\RubricaScheda;
use App\Models\SavedFilter;
use App\Models\Scadenza;
use App\Models\ScambioTurno;
use App\Models\Sede;
use App\Models\SedutaAmmissione;
use App\Models\ServizioCorso;
use App\Models\Sinistro;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Sondaggio;
use App\Models\Spazio;
use App\Models\SpesaBando;
use App\Models\SpesaCinquePerMille;
use App\Models\SpesaEvento;
use App\Models\Sponsor;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Models\Tag;
use App\Models\TagAssociazione;
use App\Models\TariffaEvento;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\TesseraTemplate;
use App\Models\TipoAbilitazione;
use App\Models\TipoServizio;
use App\Models\TipoSocio;
use App\Models\TrattamentoDati;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Tutela;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Models\VersioneTesto;
use App\Models\ViaggioMezzo;
use App\Models\ViolazioneDati;
use App\Models\VocePreventivo;
use App\Models\VoceTrasparenza;
use App\Models\VolontarioRegistro;
use App\Models\VotazioneRiunione;
use App\Models\WebhookUscita;
use Illuminate\Database\Eloquent\Model;

/**
 * Tutto ciò che il registro modifiche può mostrare, per area. Un modello che
 * scrive nel registro va messo qui, con il permesso del suo modulo, oppure
 * tra gli esclusi con il motivo: TipiAttivitaTest fallisce se manca.
 *
 * Nel dubbio un tipo è riservato: dati sulla salute, tutela, documenti e
 * schede riservate mostrano solo data, operatore e tipo di attività.
 */
final class TipiAttivita
{
    /**
     * @api letto anche da TipiAttivitaTest
     *
     * @var array<class-string<Model>, string> modello => perché non compare
     */
    public const ESCLUSI = [
        EmailQueue::class => 'coda delle email: una riga per destinatario, con il testo del messaggio',
        EmailLog::class => 'storico delle email: una riga per destinatario',
        SavedFilter::class => 'filtri salvati da una persona per sé, anche con i nomi cercati',
        TagAssociazione::class => 'tag con cui il super admin raggruppa le associazioni: sono dell\'installazione, non di una di loro',
    ];

    private const IMPOSTAZIONI = 'manageSettings@'.Associazione::class;

    /** @return array<string, array<string, TipoAttivita>> area => etichetta => tipo */
    public static function perArea(): array
    {
        return [
            'Soci' => [
                'Socio' => new TipoAttivita(Socio::class, Socio::class, ['nome', 'cognome'], rotta: 'soci.show', nascosti: ['note', 'tutore_nome', 'tutore_telefono', 'tutore_email', 'tutore_codice_fiscale'], letture: false),
                'Domanda di iscrizione' => new TipoAttivita(RichiestaIscrizione::class, 'iscrizioni.view', di: 'socio'),
                'Nota socio' => new TipoAttivita(NotaSocio::class, NotaSocio::class, di: 'socio'),
                'Nucleo familiare' => new TipoAttivita(Nucleo::class, Nucleo::class, ['nome']),
                'Passaggio di consegne' => new TipoAttivita(PassaggioConsegne::class, PassaggioConsegne::class, ['persona'], rotta: 'passaggi-consegne.show'),
                'Carica sociale' => new TipoAttivita(Carica::class, Carica::class, ['ruolo'], 'socio'),
                'Cessazione' => new TipoAttivita(Cessazione::class, Cessazione::class, ['tipo'], 'socio', nascosti: ['motivo']),
                'Dimissioni online' => new TipoAttivita(RichiestaRecesso::class, Cessazione::class, di: 'socio'),
                'Richiesta di modifica dei dati' => new TipoAttivita(RichiestaModificaDati::class, RichiestaModificaDati::class, di: 'socio', nascosti: ['proposte']),
                'Attestato di partecipazione' => new TipoAttivita(AttestatoPartecipazione::class, Socio::class, ['titolo'], 'socio'),
                'Consegna di materiale' => new TipoAttivita(ConsegnaMateriale::class, ConsegnaMateriale::class, di: 'socio'),
                'Materiale per i soci' => new TipoAttivita(ArticoloMateriale::class, ArticoloMateriale::class, ['nome'], rotta: 'materiale.show'),
                'Gruppo di soci' => new TipoAttivita(GruppoDinamico::class, GruppoDinamico::class, ['nome_gruppo']),
                'Tag' => new TipoAttivita(Tag::class, Tag::class, ['nome_tag']),
                'Tipo di socio' => new TipoAttivita(TipoSocio::class, TipoSocio::class, ['nome']),
                'Categoria di socio' => new TipoAttivita(CategoriaSocio::class, CategoriaSocio::class, ['nome']),
                'Campo personalizzato' => new TipoAttivita(CampoPersonalizzato::class, CampoPersonalizzato::class, ['nome_campo']),
                'Modello di esportazione' => new TipoAttivita(ModelloEsportazione::class, ModelloEsportazione::class, ['nome'], rotta: 'modelli-esportazione.edit', apre: 'update'),
                'Account del sito' => new TipoAttivita(Account::class, Account::class, ['nome', 'cognome'], rotta: 'accounts.show'),
            ],
            'Dati riservati' => [
                'Documento del socio' => new TipoAttivita(DocumentoSocio::class, DocumentoSocio::class, riservato: true),
                'Valore di un campo personalizzato' => new TipoAttivita(ValoreCampoPersonalizzato::class, Socio::class, riservato: true),
                'Tutela di un minore' => new TipoAttivita(Tutela::class, Account::class, riservato: true),
                'Scheda riservata di un minore' => new TipoAttivita(Socio::class, 'minori.salute', riservato: true, letture: true),
                'Infortunio' => new TipoAttivita(Sinistro::class, Sinistro::class, riservato: true),
                'Beneficiario' => new TipoAttivita(Beneficiario::class, Beneficiario::class, riservato: true),
                'Abilitazione o controllo' => new TipoAttivita(Abilitazione::class, Abilitazione::class, riservato: true),
                'Firma di un modulo' => new TipoAttivita(FirmaModulo::class, [Socio::class, RichiestaIscrizione::class], riservato: true),
                'Candidatura da volontario' => new TipoAttivita(CandidaturaVolontario::class, CandidaturaVolontario::class, riservato: true),
                'Dichiarazione di interessi' => new TipoAttivita(DichiarazioneInteressi::class, Riunione::class, riservato: true),
                'Responsabile safeguarding' => new TipoAttivita(ResponsabileSafeguarding::class, [ResponsabileSafeguarding::class, 'struttura.update'], riservato: true),
                'Richiesta sui dati personali' => new TipoAttivita(RichiestaInteressato::class, RichiestaInteressato::class, riservato: true),
                'Violazione di dati personali' => new TipoAttivita(ViolazioneDati::class, ViolazioneDati::class, riservato: true),
                'Scheda della rubrica dei soci' => new TipoAttivita(RubricaScheda::class, [Socio::class, self::IMPOSTAZIONI], riservato: true),
            ],
            'Tessere e quote' => [
                'Tessera' => new TipoAttivita(Tessera::class, Tessera::class, ['numero_tessera'], 'socio'),
                'Modello di tessera' => new TipoAttivita(TesseraTemplate::class, Tessera::class, ['titolo']),
                'Quota' => new TipoAttivita(Quota::class, Quota::class, ['anno'], 'socio'),
                'Riduzione delle quote' => new TipoAttivita(RiduzioneQuota::class, RiduzioneQuota::class, ['nome']),
                'Ricevuta' => new TipoAttivita(Ricevuta::class, Quota::class),
                'Mandato SEPA' => new TipoAttivita(MandatoSepa::class, MandatoSepa::class, ['riferimento'], 'socio'),
                'Distinta SEPA' => new TipoAttivita(DistintaSepa::class, DistintaSepa::class, ['addebito_il'], rotta: 'sepa.show'),
                'Addebito SEPA' => new TipoAttivita(AddebitoSepa::class, DistintaSepa::class, di: 'distinta'),
                'Impostazioni dei pagamenti' => new TipoAttivita(PaymentGatewaySetting::class, 'gestisciImpostazioni@'.Quota::class),
            ],
            'Economia' => [
                'Movimento di prima nota' => new TipoAttivita(Movimento::class, Movimento::class, ['descrizione']),
                'Movimento ricorrente' => new TipoAttivita(MovimentoRicorrente::class, MovimentoRicorrente::class, ['descrizione'], rotta: 'movimenti-ricorrenti.edit', apre: 'update'),
                'Movimento da registrare' => new TipoAttivita(PropostaMovimento::class, Movimento::class, ['data'], 'ricorrente'),
                'Categoria di prima nota' => new TipoAttivita(CategoriaMovimento::class, CategoriaMovimento::class, ['nome']),
                'Conto o cassa' => new TipoAttivita(Conto::class, Conto::class, ['nome'], rotta: 'conti.show'),
                'Conta di cassa' => new TipoAttivita(ContaCassa::class, Conto::class, ['data'], sede: ['conto_id', Conto::class]),
                'Giroconto' => new TipoAttivita(Giroconto::class, Conto::class, ['data', 'descrizione'], sede: ['da_conto_id', Conto::class]),
                'Riga della banca' => new TipoAttivita(RigaBanca::class, RigaBanca::class, ['descrizione']),
                'Donazione' => new TipoAttivita(Donazione::class, Donazione::class),
                'Donazione ricorrente' => new TipoAttivita(DonazioneRicorrente::class, DonazioneRicorrente::class),
                'Fattura emessa' => new TipoAttivita(FatturaEmessa::class, FatturaEmessa::class, ['numero', 'anno'], rotta: 'fatture.show'),
                'Fattura ricevuta' => new TipoAttivita(FatturaRicevuta::class, FatturaRicevuta::class, ['numero', 'fornitore']),
                'Rimborso spese' => new TipoAttivita(RimborsoSpese::class, RimborsoSpese::class, ['descrizione'], 'socio', rotta: 'rimborsi.show'),
                'Rimborso di un evento' => new TipoAttivita(RimborsoPrenotazione::class, RimborsoPrenotazione::class, di: 'evento'),
                'Distinta di bonifici' => new TipoAttivita(DistintaBonifici::class, DistintaBonifici::class, ['esecuzione_il'], rotta: 'bonifici.show'),
                'Bonifico' => new TipoAttivita(Bonifico::class, DistintaBonifici::class, ['causale'], di: 'distinta'),
                'Raccolta fondi' => new TipoAttivita(RaccoltaFondi::class, RaccoltaFondi::class, ['nome'], rotta: 'raccolte.show'),
                'Lotteria o tombola' => new TipoAttivita(ManifestazioneSorte::class, ManifestazioneSorte::class, ['nome'], rotta: 'sorte.show'),
                'Cinque per mille' => new TipoAttivita(ContributoCinquePerMille::class, ContributoCinquePerMille::class, ['anno_finanziario'], rotta: 'cinque-per-mille.show'),
                'Spesa del cinque per mille' => new TipoAttivita(SpesaCinquePerMille::class, ContributoCinquePerMille::class, ['descrizione'], 'contributo'),
                'Preventivo' => new TipoAttivita(VocePreventivo::class, VocePreventivo::class, ['anno'], 'categoria'),
                'Rendiconto per cassa' => new TipoAttivita(RendicontoCassa::class, RendicontoCassa::class, ['anno']),
                'Esercizio' => new TipoAttivita(Esercizio::class, RendicontoCassa::class, ['dal', 'al']),
                'Elenco per la trasparenza' => new TipoAttivita(ElencoTrasparenza::class, ElencoTrasparenza::class, ['anno']),
                'Voce per la trasparenza' => new TipoAttivita(VoceTrasparenza::class, ElencoTrasparenza::class, ['causale'], 'elenco'),
            ],
            'Eventi' => [
                'Evento' => new TipoAttivita(Evento::class, Evento::class, ['titolo'], rotta: 'eventi.partecipanti.index'),
                'Prenotazione' => new TipoAttivita(Prenotazione::class, Evento::class, di: 'evento'),
                'Tariffa di un evento' => new TipoAttivita(TariffaEvento::class, Evento::class, ['nome'], 'evento'),
                'Spesa di un evento' => new TipoAttivita(SpesaEvento::class, Evento::class, ['descrizione'], 'evento'),
                // Il suo scope guarda la sede del socio: qui conta anche quella dell'evento
                'Partecipante' => new TipoAttivita(EventoPartecipante::class, Evento::class, di: 'evento', sede: ['evento_id', Evento::class]),
            ],
            'Sport e corsi' => [
                'Corso' => new TipoAttivita(Corso::class, Corso::class, ['nome'], rotta: 'corsi.show'),
                'Periodo di un corso' => new TipoAttivita(PeriodoCorso::class, Corso::class, ['nome'], 'corso'),
                'Servizio di un corso' => new TipoAttivita(ServizioCorso::class, Corso::class, ['nome'], 'corso'),
                'Piano di abbonamento' => new TipoAttivita(PianoAbbonamento::class, PianoAbbonamento::class, ['nome'], 'corso'),
                'Iscrizione a un corso' => new TipoAttivita(IscrizioneCorso::class, IscrizioneCorso::class, di: 'socio', nascosti: ['note']),
                'Carnet' => new TipoAttivita(Carnet::class, Carnet::class, ['nome'], 'socio', rotta: 'carnet.show'),
                'Squadra' => new TipoAttivita(Squadra::class, Squadra::class, ['nome'], rotta: 'squadre.show'),
                'Membro di una squadra' => new TipoAttivita(SquadraMembro::class, Squadra::class, di: 'socio'),
                'Convocazione' => new TipoAttivita(Convocazione::class, Convocazione::class, ['titolo'], rotta: 'convocazioni.show'),
                'Risposta a una convocazione' => new TipoAttivita(Convocato::class, Convocazione::class, di: 'socio', nascosti: ['motivo']),
                'Tesseramento sportivo' => new TipoAttivita(TesseramentoSportivo::class, TesseramentoSportivo::class, ['numero_tessera'], 'socio'),
                'Affiliazione sportiva' => new TipoAttivita(AffiliazioneSportiva::class, self::IMPOSTAZIONI, ['nome']),
                'Istruttore' => new TipoAttivita(Istruttore::class, Istruttore::class, ['nome', 'cognome'], rotta: 'istruttori.show'),
                'Istruttore di un corso' => new TipoAttivita(CorsoIstruttore::class, [Corso::class, Istruttore::class], di: 'istruttore'),
                'Ore di un istruttore' => new TipoAttivita(OraIstruttore::class, OraIstruttore::class, ['data'], 'istruttore'),
                'Ore proposte da un istruttore' => new TipoAttivita(PropostaOre::class, OraIstruttore::class, ['data'], 'istruttore'),
                'Compenso di un istruttore' => new TipoAttivita(CompensoIstruttore::class, CompensoIstruttore::class, di: 'istruttore', rotta: 'compensi-istruttori.show'),
            ],
            'Volontari' => [
                'Turno' => new TipoAttivita(Turno::class, Turno::class, ['titolo'], rotta: 'turni.show'),
                'Assegnazione a un turno' => new TipoAttivita(TurnoAssegnazione::class, Turno::class, di: 'socio', nascosti: ['motivo_rinuncia']),
                'Sostituzione in un turno' => new TipoAttivita(ScambioTurno::class, Turno::class),
                'Mansione' => new TipoAttivita(Mansione::class, Mansione::class, ['nome']),
                'Registro dei volontari' => new TipoAttivita(VolontarioRegistro::class, VolontarioRegistro::class, ['nome', 'cognome'], rotta: 'registro-volontari.edit', apre: 'update'),
                'Polizza dei volontari' => new TipoAttivita(PolizzaVolontari::class, PolizzaVolontari::class, ['compagnia', 'numero']),
                'Tipo di abilitazione' => new TipoAttivita(TipoAbilitazione::class, TipoAbilitazione::class, ['nome']),
                'Tipo di servizio' => new TipoAttivita(TipoServizio::class, Beneficiario::class, ['nome']),
            ],
            'Spazi e inventario' => [
                'Spazio' => new TipoAttivita(Spazio::class, Spazio::class, ['nome']),
                'Prenotazione di uno spazio' => new TipoAttivita(PrenotazioneSpazio::class, PrenotazioneSpazio::class, ['titolo'], 'spazio'),
                'Attrezzatura' => new TipoAttivita(Attrezzatura::class, Attrezzatura::class, ['nome'], rotta: 'attrezzature.show'),
                'Appuntamento con la segreteria' => new TipoAttivita(Appuntamento::class, RichiestaSegreteria::class, di: 'socio'),
                'Orario della segreteria' => new TipoAttivita(FasciaAppuntamento::class, RichiestaSegreteria::class, ['dalle', 'alle']),
                'Passaggio in auto' => new TipoAttivita(PassaggioAuto::class, Evento::class, di: 'socio'),
                'Posto in auto' => new TipoAttivita(PostoAuto::class, Evento::class, di: 'socio'),
                'Prestito chiesto da un socio' => new TipoAttivita(RichiestaPrestito::class, PrestitoAttrezzatura::class, di: 'attrezzatura'),
                'Prestito di attrezzatura' => new TipoAttivita(PrestitoAttrezzatura::class, PrestitoAttrezzatura::class, di: 'attrezzatura'),
                'Controllo di un bene' => new TipoAttivita(ControlloAttrezzatura::class, ControlloAttrezzatura::class, ['tipo'], 'attrezzatura'),
                'Intervento su un bene' => new TipoAttivita(InterventoAttrezzatura::class, InterventoAttrezzatura::class, ['descrizione'], 'attrezzatura'),
                'Foglio di viaggio' => new TipoAttivita(ViaggioMezzo::class, ViaggioMezzo::class, ['partito_il'], 'attrezzatura'),
            ],
            'Riunioni e verbali' => [
                'Riunione' => new TipoAttivita(Riunione::class, Riunione::class, ['titolo'], rotta: 'riunioni.show'),
                'Partecipante a una riunione' => new TipoAttivita(RiunionePartecipante::class, Riunione::class, di: 'riunione'),
                'Delega' => new TipoAttivita(DelegaRiunione::class, Riunione::class, di: 'riunione'),
                'Votazione' => new TipoAttivita(VotazioneRiunione::class, Riunione::class, di: 'riunione'),
                'Conflitto di interessi' => new TipoAttivita(ConflittoRiunione::class, Riunione::class, di: 'riunione', nascosti: ['motivazione']),
                'Elezione' => new TipoAttivita(Elezione::class, Riunione::class, ['organo'], 'riunione'),
                'Candidatura' => new TipoAttivita(Candidatura::class, Riunione::class, di: 'socio'),
                'Seduta di ammissione' => new TipoAttivita(SedutaAmmissione::class, [Riunione::class, RichiestaIscrizione::class], ['delibera_numero'], 'riunione', tutteLeSedi: true),
                'Modello di delibera' => new TipoAttivita(ModelloDelibera::class, ModelloDelibera::class, ['nome']),
                'Proposta dei soci' => new TipoAttivita(Proposta::class, Proposta::class, ['titolo'], rotta: 'proposte.show'),
                'Richiesta alla segreteria' => new TipoAttivita(RichiestaSegreteria::class, RichiestaSegreteria::class, ['argomento'], 'socio', rotta: 'segreteria.show'),
                'Verbale' => new TipoAttivita(Verbale::class, Verbale::class, ['titolo']),
                'Firmatario di un verbale' => new TipoAttivita(VerbaleFirmatario::class, Verbale::class, ['ruolo'], 'verbale'),
                'Protocollo' => new TipoAttivita(RegistrazioneProtocollo::class, RegistrazioneProtocollo::class, ['numero', 'anno', 'oggetto']),
                // Può essere del protocollo o dei soci: servono tutti e due i permessi
                'Copia archiviata di un registro' => new TipoAttivita(RegistroArchiviato::class, [RegistrazioneProtocollo::class, VolontarioRegistro::class], ['tipo', 'anno']),
                'Consultazione dei libri' => new TipoAttivita(RichiestaConsultazione::class, RichiestaConsultazione::class, ['libro'], 'socio', rotta: 'consultazioni.show'),
            ],
            'Documenti e scadenze' => [
                'Documento' => new TipoAttivita(Documento::class, Documento::class, ['nome_file']),
                'Documento da firmare' => new TipoAttivita(RichiestaFirma::class, RichiestaFirma::class, ['titolo'], rotta: 'firme.show'),
                'Firma di un documento' => new TipoAttivita(FirmaDocumento::class, RichiestaFirma::class, di: 'richiesta'),
                'Bilancio sociale' => new TipoAttivita(BilancioSociale::class, BilancioSociale::class, ['anno'], rotta: 'bilancio-sociale.show'),
                'Manuale operativo' => new TipoAttivita(ManualePagina::class, ManualePagina::class, ['titolo'], rotta: 'manuale.show'),
                'Checklist del manuale' => new TipoAttivita(ManualeEsecuzione::class, ManualePagina::class, ['titolo'], 'pagina'),
                'Scadenza' => new TipoAttivita(Scadenza::class, Scadenza::class, ['titolo']),
                'Attività admin' => new TipoAttivita(AttivitaAdmin::class, AttivitaAdmin::class, ['titolo']),
                'Adempimento' => new TipoAttivita(Adempimento::class, Adempimento::class, ['titolo']),
                'Adempimento dell\'anno' => new TipoAttivita(AdempimentoAnno::class, Adempimento::class, ['anno'], 'adempimento'),
                'Pratica del registro' => new TipoAttivita(PraticaRegistro::class, PraticaRegistro::class, ['tipo'], rotta: 'pratiche.show'),
            ],
            'Progetti e contatti' => [
                'Progetto' => new TipoAttivita(Progetto::class, Progetto::class, ['nome'], rotta: 'progetti.show'),
                'Risultato di un progetto' => new TipoAttivita(IndicatoreProgetto::class, Progetto::class, ['nome'], 'progetto'),
                'Valore di un risultato' => new TipoAttivita(RilevazioneIndicatore::class, Progetto::class, di: 'indicatore', nascosti: ['nota']),
                'Tappa di un progetto' => new TipoAttivita(MilestoneProgetto::class, Progetto::class, ['titolo'], 'progetto'),
                'Bando' => new TipoAttivita(Bando::class, Bando::class, ['titolo'], rotta: 'bandi.show'),
                'Spesa di un bando' => new TipoAttivita(SpesaBando::class, Bando::class, ['voce'], 'bando'),
                'Contatto esterno' => new TipoAttivita(ContattoEsterno::class, ContattoEsterno::class, ['nome']),
                'Trattativa' => new TipoAttivita(OpportunitaCrm::class, OpportunitaCrm::class),
                'Sponsor' => new TipoAttivita(Sponsor::class, Sponsor::class, ['nome']),
            ],
            'Comunicazione' => [
                'Annuncio' => new TipoAttivita(Annuncio::class, Annuncio::class, ['titolo'], rotta: 'annunci.edit', apre: 'update'),
                'Newsletter' => new TipoAttivita(NewsletterInviata::class, NewsletterInviata::class, ['titolo']),
                'Comunicazione ai soci' => new TipoAttivita(ComunicazioneProgrammata::class, ComunicazioneProgrammata::class, ['oggetto']),
                'Lettera' => new TipoAttivita(Lettera::class, Lettera::class, ['oggetto'], rotta: 'lettere.show'),
                'Modello di email' => new TipoAttivita(EmailTemplate::class, EmailTemplate::class, ['nome']),
                'Sondaggio' => new TipoAttivita(Sondaggio::class, Sondaggio::class, ['domanda'], rotta: 'sondaggi.show'),
                'Modulo online' => new TipoAttivita(ModuloOnline::class, ModuloOnline::class, ['titolo'], rotta: 'moduli-online.show'),
                'Convenzione' => new TipoAttivita(Convenzione::class, Convenzione::class, ['nome'], rotta: 'convenzioni.edit', apre: 'update'),
                'Spazio di discussione' => new TipoAttivita(DiscussioneSpazio::class, DiscussioneSpazio::class, ['nome']),
                'Discussione' => new TipoAttivita(Discussione::class, DiscussioneSpazio::class, ['titolo'], 'spazio'),
                'Messaggio di una discussione' => new TipoAttivita(DiscussioneMessaggio::class, DiscussioneSpazio::class, di: 'discussione', nascosti: ['testo', 'allegati']),
                'Partecipante alle discussioni' => new TipoAttivita(DiscussioneProfilo::class, DiscussioneSpazio::class, di: 'socio', nascosti: ['sospeso_motivo']),
            ],
            'Impostazioni' => [
                'Associazione' => new TipoAttivita(Associazione::class, self::IMPOSTAZIONI, ['nome']),
                'Operatore' => new TipoAttivita(Utente::class, 'gestisciRuoli@'.Utente::class, ['nome', 'cognome']),
                'Sede' => new TipoAttivita(Sede::class, self::IMPOSTAZIONI, ['nome']),
                'Chiusura' => new TipoAttivita(Chiusura::class, Chiusura::class, ['descrizione']),
                'Posta in uscita' => new TipoAttivita(SmtpSetting::class, SmtpSetting::class, ['smtp_host']),
                'Chiave API' => new TipoAttivita(ApiKey::class, ApiKey::class, ['nome']),
                'Webhook' => new TipoAttivita(WebhookUscita::class, WebhookUscita::class, ['nome'], rotta: 'webhook.show', apre: 'update'),
                'Azione esterna' => new TipoAttivita(AzioneEsterna::class, AzioneEsterna::class, ['nome'], rotta: 'azioni-esterne.show', apre: 'update'),
                'Archivio dei dati' => new TipoAttivita(Esportazione::class, 'esportaTutto@'.Associazione::class),
                'Documento safeguarding' => new TipoAttivita(DocumentoSafeguarding::class, DocumentoSafeguarding::class, ['tipo']),
                'Testo per i soci' => new TipoAttivita(VersioneTesto::class, VersioneTesto::class, ['titolo'], rotta: 'privacy-registri.testi.show'),
                'Trattamento di dati' => new TipoAttivita(TrattamentoDati::class, TrattamentoDati::class, ['nome'], rotta: 'privacy-registri.edit', apre: 'update'),
                'Regola di conservazione' => new TipoAttivita(RegolaConservazione::class, RegolaConservazione::class, ['categoria']),
            ],
        ];
    }

    /** @return array<string, TipoAttivita> etichetta => tipo, di tutte le aree */
    public static function tutti(): array
    {
        return array_merge(...array_values(self::perArea()));
    }
}
