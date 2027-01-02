<?php

namespace App\Services\AnagraficaPro;

use App\Models\Abilitazione;
use App\Models\Account;
use App\Models\Appuntamento;
use App\Models\AttestatoPartecipazione;
use App\Models\CandidaturaVolontario;
use App\Models\Carnet;
use App\Models\ConsegnaMateriale;
use App\Models\Convocato;
use App\Models\Corso;
use App\Models\DocumentoSocio;
use App\Models\EventoPartecipante;
use App\Models\FirmaDocumento;
use App\Models\FirmaModulo;
use App\Models\Intervento;
use App\Models\IscrizioneCorso;
use App\Models\IscrizionePush;
use App\Models\Istruttore;
use App\Models\LetteraDestinatario;
use App\Models\MandatoSepa;
use App\Models\MovimentoIngresso;
use App\Models\PagamentoCumulativo;
use App\Models\PagamentoCumulativoRiga;
use App\Models\PagamentoDaVerificare;
use App\Models\PassaggioAuto;
use App\Models\PassaggioConsegne;
use App\Models\PostoAuto;
use App\Models\PrenotazioneSpazio;
use App\Models\PresaVisione;
use App\Models\PresenzaSede;
use App\Models\PrestitoAttrezzatura;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaRecesso;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoSpese;
use App\Models\RispostaModulo;
use App\Models\ScambioTurno;
use App\Models\SchedaMinore;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\SquadraMembro;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Models\VerbaleFirmatario;
use App\Models\ViaggioMezzo;
use App\Models\VolontarioRegistro;
use App\Services\Asd\CorsiService;
use App\Services\Attestati\AttestatiPartecipazione;
use App\Services\Economia\EstrattoContoService;
use App\Services\Esportazione\MappaDati;
use App\Services\Soci\SocioActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Merge assistito dei soci duplicati (f.24 PIANO-VITA-SOCIALE):
 * sposta sul socio principale tessere, quote, prenotazioni (via account
 * collegato e partecipazioni eventi), documenti, storico, presenze in sede
 * pagamenti da verificare (con le righe di credito dell'estratto conto),
 * tesseramenti sportivi, iscrizioni ai corsi, carnet, schede istruttore e
 * firme dei moduli pubblici (modalità ASD/SSD)
 * del duplicato, turni, cariche, riunioni e il resto della vita associativa
 * (UnioneVitaAssociativa), completa i campi anagrafici mancanti e soft-elimina il
 * duplicato.
 */
class MergeSociService
{
    /** Campi anagrafici copiati dal duplicato se vuoti sul principale. */
    private const CAMPI_COMPLETABILI = [
        'email', 'telefono', 'codice_fiscale', 'data_nascita',
        'indirizzo', 'citta', 'provincia', 'cap', 'nucleo_id',
    ];

    /**
     * Campi con unique per tenant su soci: vanno prima liberati sul
     * duplicato (anche da soft-deleted la riga resta nel vincolo unique).
     */
    private const CAMPI_UNIQUE = ['email', 'codice_fiscale'];

    public function __construct(
        private readonly SocioActivityLogger $activityLogger,
        private readonly EstrattoContoService $estrattoConto,
        private readonly UnioneVitaAssociativa $vitaAssociativa,
    ) {}

    /**
     * @return array{tessere: int, quote: int, documenti: int, storico: int, partecipazioni: int, presenze: int, pagamenti: int, tesseramenti_sportivi: int, iscrizioni_corso: int, carnet: int, istruttori: int, firme_modulo: int, cariche: int, turni: int, riunioni: int, account_spostato: bool, avvisi: list<string>}
     */
    public function merge(Socio $principale, Socio $duplicato, ?Utente $autore = null): array
    {
        if ($principale->id === $duplicato->id) {
            throw new InvalidArgumentException('Il socio principale e il duplicato coincidono.');
        }

        if ($principale->associazione_id !== $duplicato->associazione_id) {
            throw new InvalidArgumentException('I soci appartengono ad associazioni diverse.');
        }

        return DB::transaction(function () use ($principale, $duplicato, $autore): array {
            $associazioneId = $principale->associazione_id;
            $avvisi = [];

            // Corsi dei due soci bloccati per primi, nello stesso ordine in cui
            // li blocca CorsiService: una promozione dalla lista d'attesa che
            // genera quote al duplicato finisce prima che si raccolgano le sue
            // quote, oppure aspetta l'unione e le genera al principale
            $corsi = IscrizioneCorso::query()->withoutGlobalScopes()
                ->whereIn('socio_id', [$principale->id, $duplicato->id])
                ->pluck('corso_id')->unique()->sort()->values();
            if ($corsi->isNotEmpty()) {
                Corso::query()->withoutGlobalScopes()->withTrashed()->whereIn('id', $corsi)->orderBy('id')->lockForUpdate()->get();
            }

            // Tessere: unique (socio_id, anno_non_annullata), issue #21. Una
            // tessera non annullata del duplicato per un anno in cui il
            // principale ne ha già una si sposta come annullata (fuori dal
            // vincolo) con un avviso: lasciarla sul duplicato la esporrebbe
            // alla cancellazione definitiva quando il cestino viene svuotato
            $anniPrincipale = Tessera::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $principale->id)
                ->where('stato', '<>', Tessera::STATO_ANNULLATA)
                ->pluck('anno_validita');

            $tessere = Tessera::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->where(fn ($q) => $q
                    ->where('stato', Tessera::STATO_ANNULLATA)
                    ->orWhereNotIn('anno_validita', $anniPrincipale))
                ->update(['socio_id' => $principale->id]);

            $conflittiTessere = Tessera::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update([
                    'socio_id' => $principale->id,
                    'stato' => Tessera::STATO_ANNULLATA,
                    'anno_non_annullata' => null,
                ]);
            $tessere += $conflittiTessere;

            if ($conflittiTessere > 0) {
                $avvisi[] = "{$conflittiTessere} tessere spostate come annullate (il principale aveva già una tessera valida per lo stesso anno).";
            }

            $idQuote = Quota::allTenants()->conAnnullate()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->pluck('id');

            $quote = Quota::allTenants()->conAnnullate()
                ->whereIn('id', $idQuote)
                ->update(['socio_id' => $principale->id]);

            // L'update in blocco salta QuotaObserver: l'estratto conto delle
            // quote spostate si riallinea qui (storno sul duplicato, addebito
            // e pagamento sul principale)
            Quota::allTenants()->conAnnullate()->whereIn('id', $idQuote)->get()
                ->each(fn (Quota $quota) => $this->estrattoConto->sincronizzaQuota($quota));

            // Pagamenti da verificare (#62) del duplicato o delle sue quote
            // (già spostate): passano al principale, e il credito tenuto
            // sull'estratto conto si riallinea (storno sul duplicato, credito
            // sul principale). Un pagamento lasciato al duplicato perderebbe
            // il socio_id alla cancellazione definitiva (nullOnDelete)
            $idPagamenti = PagamentoDaVerificare::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where(fn ($q) => $q
                    ->where('socio_id', $duplicato->id)
                    ->orWhereIn('quota_id', $idQuote))
                ->pluck('id');

            $pagamenti = PagamentoDaVerificare::query()->withoutGlobalScopes()
                ->whereIn('id', $idPagamenti)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            PagamentoDaVerificare::query()->withoutGlobalScopes()->whereIn('id', $idPagamenti)->get()
                ->each(fn (PagamentoDaVerificare $pagamento) => $this->estrattoConto->sincronizzaCredito($pagamento));

            // Presenze in sede (#49): vanno spostate prima del delete, perché
            // l'hook deleted di Socio anonimizza quelle rimaste al duplicato
            $presenze = PresenzaSede::withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Documenti del fascicolo (inclusi quelli nel cestino soft delete)
            $documenti = DocumentoSocio::allTenants()
                ->withTrashed()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Tesseramenti sportivi (modalità ASD/SSD, issue #83): nessun
            // vincolo unique, si spostano tutti
            $tesseramentiSportivi = TesseramentoSportivo::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Iscrizioni ai corsi: unique (corso_id, socio_id). Dove sono
            // iscritti entrambi resta un'iscrizione sola, con le quote di
            // tutte e due e il posto liberato al primo in lista d'attesa;
            // le altre si spostano
            $iscrizioniUnite = app(CorsiService::class)->unisciIscrizioniDoppie($principale, $duplicato, $autore);
            $corsiPrincipale = IscrizioneCorso::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $principale->id)
                ->pluck('corso_id');
            $iscrizioniCorso = IscrizioneCorso::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->whereNotIn('corso_id', $corsiPrincipale)
                ->update(['socio_id' => $principale->id]);
            if ($iscrizioniUnite > 0) {
                $avvisi[] = "{$iscrizioniUnite} iscrizioni ai corsi unite: il principale era già iscritto agli stessi corsi (le quote restano collegate al corso).";
            }

            // Carnet (con i loro movimenti): nessun vincolo unique
            $carnet = Carnet::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Schede istruttore collegate al socio (fase 4): nessun vincolo
            // unique, ore e compensi restano legati alla scheda
            // Firme dei moduli pubblici (fase 5): seguono i documenti del
            // socio a cui si riferiscono, nessun vincolo unique
            $firmeModulo = FirmaModulo::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // L'autorizzazione alle schede dei minori vale per la persona: dopo l'unione va ridata
            $istruttori = Istruttore::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->get()->each(fn (Istruttore $i) => $i->update(['socio_id' => $principale->id]))->count();

            $storico = StoricoAttivitaSocio::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Partecipazioni eventi: unique (evento_id, socio_id) — si spostano
            // solo quelle senza conflitto col principale
            $eventiPrincipale = EventoPartecipante::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $principale->id)
                ->pluck('evento_id');

            $partecipazioni = EventoPartecipante::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->whereNotIn('evento_id', $eventiPrincipale)
                ->update(['socio_id' => $principale->id]);

            // Chi aveva confermato solo con la scheda doppia risulta confermato
            foreach (EventoPartecipante::allTenants()->where('associazione_id', $associazioneId)->where('socio_id', $duplicato->id)->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)->get() as $conferma) {
                EventoPartecipante::allTenants()->where('evento_id', $conferma->evento_id)->where('socio_id', $principale->id)->where('stato_partecipazione', '!=', EventoPartecipante::STATO_CONFERMATO)
                    ->update(['stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO, 'data_conferma' => $conferma->data_conferma]);
            }

            $conflittiPartecipazioni = EventoPartecipante::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->count();

            if ($conflittiPartecipazioni > 0) {
                $avvisi[] = "{$conflittiPartecipazioni} partecipazioni a eventi non spostate (il principale risultava già partecipante).";
            }

            // Registro dei volontari, mandati SEPA, rimborsi spese, materiale
            // e dispositivi push: nessun vincolo sul socio, si spostano tutti
            // Una sola scheda del minore per socio: vale quella del principale
            if (! SchedaMinore::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->exists()) {
                SchedaMinore::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('socio_id', $duplicato->id)->update(['socio_id' => $principale->id]);
            } elseif (SchedaMinore::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id)->exists()) {
                $avvisi[] = 'Entrambi avevano la scheda del minore: vale quella del principale. Quella del duplicato può avere allergie o farmaci diversi: per leggerla ripristina il duplicato dal cestino.';
            }

            foreach ([VolontarioRegistro::class, MandatoSepa::class, RimborsoSpese::class, ConsegnaMateriale::class, IscrizionePush::class, PrenotazioneSpazio::class, MovimentoIngresso::class, Abilitazione::class, Sinistro::class, Intervento::class, RispostaModulo::class, RichiestaInteressato::class, PagamentoCumulativo::class, PagamentoCumulativoRiga::class, CandidaturaVolontario::class, RichiestaConsultazione::class, RichiestaRecesso::class, PassaggioConsegne::class, RichiestaSegreteria::class, ViaggioMezzo::class, PrestitoAttrezzatura::class, RichiestaPrestito::class, Appuntamento::class, PassaggioAuto::class, PostoAuto::class] as $modello) {
                $modello::query()->withoutGlobalScopes()
                    ->where('associazione_id', $associazioneId)
                    ->where('socio_id', $duplicato->id)
                    ->update(['socio_id' => $principale->id]);
            }
            ScambioTurno::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('sostituto_id', $duplicato->id)->update(['sostituto_id' => $principale->id]);
            // Attestati: se entrambi hanno quello della stessa attività, quello della scheda doppia si annulla
            foreach (['evento_id', 'corso_id'] as $campo) {
                AttestatoPartecipazione::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                    ->where('socio_id', $duplicato->id)->where('valido', true)
                    ->whereIn($campo, AttestatoPartecipazione::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->where('valido', true)->whereNotNull($campo)->pluck($campo))
                    ->get()->each(fn (AttestatoPartecipazione $a) => app(AttestatiPartecipazione::class)->annulla($a));
            }
            AttestatoPartecipazione::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)->update(['socio_id' => $principale->id]);
            // Squadre e convocazioni: una riga per socio (unique), vale quella del principale
            foreach ([[SquadraMembro::class, 'squadra_id'], [Convocato::class, 'convocazione_id']] as [$modello, $campo]) {
                $modello::query()->withoutGlobalScopes()
                    ->where('associazione_id', $associazioneId)
                    ->where('socio_id', $duplicato->id)
                    ->whereNotIn($campo, $modello::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->pluck($campo))
                    ->update(['socio_id' => $principale->id]);
            }
            // Una risposta data con la scheda doppia non si perde; le altre righe doppie si tolgono
            foreach (Convocato::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('socio_id', $duplicato->id)->where('stato', '!=', Convocato::IN_ATTESA)->get() as $risposta) {
                Convocato::query()->withoutGlobalScopes()->where('convocazione_id', $risposta->convocazione_id)->where('socio_id', $principale->id)->where('stato', Convocato::IN_ATTESA)
                    ->update($risposta->only(['stato', 'motivo', 'risposto_da', 'risposto_il']));
            }
            foreach ([SquadraMembro::class, Convocato::class] as $modello) {
                $modello::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('socio_id', $duplicato->id)->delete();
            }

            // Una lettera a entrambi resta una sola volta (unique lettera + socio)
            LetteraDestinatario::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id)
                ->whereNotIn('lettera_id', LetteraDestinatario::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->pluck('lettera_id'))
                ->update(['socio_id' => $principale->id]);
            // Una conferma per testo: se c'è già, la doppia resta sulla scheda nel cestino
            PresaVisione::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id)
                ->whereNotIn('versione_id', PresaVisione::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->pluck('versione_id'))
                ->update(['socio_id' => $principale->id]);
            $mandati = MandatoSepa::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->whereNull('revocato_il')->count();
            if ($mandati > 1) {
                $avvisi[] = "Il socio ha ora {$mandati} mandati SEPA attivi: si usa il più recente, revoca gli altri.";
            }
            $iscrizioni = VolontarioRegistro::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->attivi()->count();
            if ($iscrizioni > 1) {
                $avvisi[] = "Il socio ha ora {$iscrizioni} iscrizioni attive nel registro dei volontari: chiudi quelle doppie.";
            }

            // Firme con codice: unique (richiesta_id, socio_id). Se entrambi
            // sono stati invitati allo stesso documento resta la firma già
            // fatta; con due firme fatte quella del duplicato resta dov'è
            $firmeDocumento = FirmaDocumento::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId);
            foreach ((clone $firmeDocumento)->where('socio_id', $duplicato->id)->lockForUpdate()->get() as $firma) {
                $altra = (clone $firmeDocumento)->where('socio_id', $principale->id)->where('richiesta_id', $firma->richiesta_id)->lockForUpdate()->first();
                if ($altra !== null && $firma->firmato_il !== null && $altra->firmato_il !== null) {
                    $avvisi[] = 'Entrambi avevano firmato lo stesso documento: la firma del duplicato resta sulla sua scheda. Scarica il registro delle firme prima di svuotare il cestino.';

                    continue;
                }
                if ($altra !== null) {
                    if ($firma->firmato_il === null) {
                        $firma->delete();

                        continue;
                    }
                    $altra->delete();
                }
                $firma->update(['socio_id' => $principale->id]);
            }

            VerbaleFirmatario::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('socio_id', $duplicato->id)->update(['socio_id' => $principale->id]);
            $this->spostaDatiDeiPlugin($principale, $duplicato, $avvisi);

            // Prenotazioni: viaggiano con l'account pubblico collegato al socio
            // (accounts.socio_id unique) — si re-collega l'account del duplicato
            // se il principale non ne ha già uno.
            $accountSpostato = $this->spostaAccount($associazioneId, $principale, $duplicato, $avvisi);

            // Il passaggio dal pannello all'area soci apre la scheda con cui la persona è
            // entrata: non diventa in automatico la chiave di un'altra
            foreach (Utente::query()->where('socio_id', $duplicato->id)->get() as $operatore) {
                $operatore->forceFill(Utente::SENZA_SOCIO)->save();
                $avvisi[] = "{$operatore->nome_completo} passava dal pannello all'area soci con la scheda doppia: ora deve collegare questa, dal suo profilo.";
            }

            // Le passkey aprono la scheda per cui sono nate, non un'altra
            if ($duplicato->passkeys()->delete() > 0) {
                $avvisi[] = 'Le passkey della scheda doppia sono state tolte: il socio può aggiungerle di nuovo dal suo profilo.';
            }

            // Vale anche per l'account del provider OpenID Connect
            if ($duplicato->oidc_sub !== null) {
                $duplicato->forceFill(Socio::SENZA_OIDC)->saveQuietly();
                $avvisi[] = 'L\'account collegato alla scheda doppia per entrare nell\'area soci è stato scollegato: il socio può collegarlo di nuovo dal suo profilo.';
            }

            // Ricevute delle prenotazioni intestate al duplicato: passano al
            // principale, l'area soci le serve solo al socio intestatario
            Ricevuta::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Completa i campi anagrafici vuoti del principale con quelli del duplicato
            $this->completaCampiMancanti($principale, $duplicato);

            // Turni, cariche, riunioni, note, consensi e il resto della vita
            // associativa: dopo i campi, perché guarda il nucleo del principale
            $vita = $this->vitaAssociativa->sposta($principale, $duplicato);
            $avvisi = [...$avvisi, ...$vita['avvisi']];

            // Traccia l'unione nello storico del principale
            $this->activityLogger->log(
                $principale,
                'Unione duplicati',
                "Unito il duplicato {$duplicato->nome_completo} (n. {$duplicato->numero_socio}) in questo socio.",
                [
                    'duplicato_id' => $duplicato->id,
                    'duplicato_numero_socio' => $duplicato->numero_socio,
                    'tessere' => $tessere,
                    'quote' => $quote,
                    'documenti' => $documenti,
                    'storico' => $storico,
                    'partecipazioni' => $partecipazioni,
                    'presenze' => $presenze,
                    'pagamenti' => $pagamenti,
                    'tesseramenti_sportivi' => $tesseramentiSportivi,
                    'iscrizioni_corso' => $iscrizioniCorso + $iscrizioniUnite,
                    'carnet' => $carnet,
                    'istruttori' => $istruttori,
                    'firme_modulo' => $firmeModulo,
                    'cariche' => $vita['cariche'],
                    'turni' => $vita['turni'],
                    'riunioni' => $vita['riunioni'],
                ]
            );

            // Soft delete del duplicato (recuperabile dal cestino soci)
            $duplicato->delete();

            return [
                'tessere' => $tessere,
                'quote' => $quote,
                'documenti' => $documenti,
                'storico' => $storico,
                'partecipazioni' => $partecipazioni,
                'presenze' => $presenze,
                'pagamenti' => $pagamenti,
                'tesseramenti_sportivi' => $tesseramentiSportivi,
                'iscrizioni_corso' => $iscrizioniCorso + $iscrizioniUnite,
                'carnet' => $carnet,
                'istruttori' => $istruttori,
                'firme_modulo' => $firmeModulo,
                'cariche' => $vita['cariche'],
                'turni' => $vita['turni'],
                'riunioni' => $vita['riunioni'],
                'account_spostato' => $accountSpostato,
                'avvisi' => $avvisi,
            ];
        });
    }

    /**
     * Le tabelle dei plugin, anche spenti: senza, le righe del duplicato
     * sparirebbero dalle pagine e poi con lo svuotamento del cestino.
     *
     * @param  list<string>  $avvisi
     */
    private function spostaDatiDeiPlugin(Socio $principale, Socio $duplicato, array &$avvisi): void
    {
        foreach (preg_grep('/^plugin_/', app(MappaDati::class)->tutte()) ?: [] as $tabella) {
            $colonne = Schema::hasColumn($tabella, 'socio_id') ? ['socio_id'] : [];
            foreach (Schema::getForeignKeys($tabella) as $chiave) {
                if ($chiave['foreign_table'] === 'soci' && count($chiave['columns']) === 1) {
                    $colonne[] = $chiave['columns'][0];
                }
            }
            foreach (array_unique($colonne) as $colonna) {
                $sposta = fn (?string $id = null) => DB::transaction(fn () => DB::table($tabella)->where($colonna, $duplicato->id)
                    ->when($id !== null, fn ($q) => $q->where('id', $id))->update([$colonna => $principale->id]));
                try {
                    $sposta();
                } catch (UniqueConstraintViolationException) {
                    // Una per volta: restano indietro solo quelle che il principale ha già
                    foreach (Schema::hasColumn($tabella, 'id') ? DB::table($tabella)->where($colonna, $duplicato->id)->pluck('id') : [] as $id) {
                        try {
                            $sposta((string) $id);
                        } catch (UniqueConstraintViolationException) {
                        }
                    }
                    $restano = DB::table($tabella)->where($colonna, $duplicato->id)->count();
                    if ($restano > 0) {
                        $avvisi[] = "{$restano} righe di un plugin ({$tabella}) non spostate: il principale ne ha già di uguali. Restano sulla scheda nel cestino.";
                    }
                }
            }
        }
    }

    /**
     * @param  list<string>  $avvisi
     */
    private function spostaAccount(string $associazioneId, Socio $principale, Socio $duplicato, array &$avvisi): bool
    {
        $accountDuplicato = Account::allTenants()
            ->where('associazione_id', $associazioneId)
            ->where('socio_id', $duplicato->id)
            ->first();

        if ($accountDuplicato === null) {
            return false;
        }

        $principaleHaAccount = Account::allTenants()
            ->where('associazione_id', $associazioneId)
            ->where('socio_id', $principale->id)
            ->exists();

        if ($principaleHaAccount) {
            // Entrambi collegati: il duplicato viene scollegato (le sue
            // prenotazioni restano sull'account, ora non più legato a un socio)
            $accountDuplicato->update(['socio_id' => null]);
            $avvisi[] = "L'account pubblico del duplicato ({$accountDuplicato->email}) è stato scollegato: il principale ha già un account.";

            return false;
        }

        $accountDuplicato->update(['socio_id' => $principale->id]);

        return true;
    }

    private function completaCampiMancanti(Socio $principale, Socio $duplicato): void
    {
        $modificato = false;
        $duplicatoModificato = false;

        foreach (self::CAMPI_COMPLETABILI as $campo) {
            // L'indirizzo segnaposto di un'unione precedente vale come vuoto
            [$suo, $altro] = array_map(fn (Socio $socio) => $campo === 'email' && preg_match('/^merged-.+@example\.invalid$/', (string) $socio->email) ? null : $socio->{$campo}, [$principale, $duplicato]);
            if (blank($suo) && filled($altro)) {
                $principale->{$campo} = $duplicato->{$campo};
                $modificato = true;

                // Il valore unique va liberato sul duplicato prima del save
                // del principale: il vincolo unique vale anche per le righe
                // soft-deleted. La colonna email è NOT NULL a schema, quindi
                // si usa un placeholder univoco (basato sull'id del duplicato);
                // il CF nullable viene normalizzato a NULL.
                if (in_array($campo, self::CAMPI_UNIQUE, true)) {
                    $duplicato->{$campo} = $campo === 'email'
                        ? 'merged-'.$duplicato->id.'@example.invalid'
                        : null;
                    $duplicatoModificato = true;
                }
            }
        }

        if ($duplicatoModificato) {
            $duplicato->saveQuietly();
        }

        if ($modificato) {
            $principale->save();
        }
    }
}
