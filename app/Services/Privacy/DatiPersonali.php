<?php

namespace App\Services\Privacy;

use App\Models\Abilitazione;
use App\Models\Accesso;
use App\Models\Account;
use App\Models\Appuntamento;
use App\Models\AttestatoPartecipazione;
use App\Models\Bonifico;
use App\Models\CandidatoSeduta;
use App\Models\CandidaturaVolontario;
use App\Models\Carnet;
use App\Models\ConsegnaMateriale;
use App\Models\Convocato;
use App\Models\DichiarazioneInteressi;
use App\Models\DiscussioneMessaggio;
use App\Models\DocumentoSocio;
use App\Models\FirmaDocumento;
use App\Models\FirmaModulo;
use App\Models\Intervento;
use App\Models\IscrizioneCorso;
use App\Models\IscrizionePush;
use App\Models\Istruttore;
use App\Models\LetteraDestinatario;
use App\Models\MandatoSepa;
use App\Models\MessaggioSegreteria;
use App\Models\MovimentoIngresso;
use App\Models\NotaSocio;
use App\Models\PagamentoCumulativo;
use App\Models\PassaggioAuto;
use App\Models\PassaggioConsegne;
use App\Models\PostoAuto;
use App\Models\Prenotazione;
use App\Models\PrenotazionePartecipante;
use App\Models\PrenotazioneSpazio;
use App\Models\PresaVisione;
use App\Models\Proposta;
use App\Models\Quota;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaRecesso;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoSpese;
use App\Models\RispostaModulo;
use App\Models\RubricaScheda;
use App\Models\ScambioTurno;
use App\Models\SessioneStaff;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\SquadraMembro;
use App\Models\Turno;
use App\Models\TurnoContributo;
use App\Models\Tutela;
use App\Models\Utente;
use App\Models\VerbaleFirmatario;
use App\Models\ViaggioMezzo;
use App\Models\VocePassaggioConsegne;
use App\Models\VolontarioRegistro;
use App\Services\Asd\SchedeMinori;
use App\Services\VolontariTurni\RelazioneTurno;
use App\Support\OraItaliana;
use App\Support\RuoliAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Raccolta dei dati personali di un socio o di un account (diritto di accesso
 * e portabilità, artt. 15 e 20 GDPR), usata dall'archivio ZIP
 * (spatie/laravel-personal-data-export) e dall'export JSON immediato.
 *
 * Ogni sezione è un elenco di righe con gli attributi dei modelli, senza
 * segreti (password, token), chiavi tecniche e contenuti pesanti (HTML delle
 * email). Le note interne della segreteria (soci.note e note_soci) sono
 * incluse nella sezione note_interne: sono dati che riguardano il socio
 * (art. 15 GDPR), con data e autore della nota.
 *
 * Le relazioni sono filtrate per socio_id/account_id, quindi il risultato non
 * dipende dallo scope di tenant (il job gira in coda senza sessione).
 */
class DatiPersonali
{
    /** Attributi mai esportati, oltre agli $hidden dei modelli. */
    private const ESCLUSI = [
        'associazione_id', 'socio_id', 'account_id', 'note', 'percorso_file', 'body_html',
        'remember_token', 'deleted_at', 'qr_code_url',
        'origine_type', 'origine_id', 'batch_id', 'queue_id',
    ];

    /**
     * @return array<string, mixed> sezione => dati
     */
    public function socio(Socio $socio): array
    {
        $socio->loadMissing(['associazione', 'sede', 'tipoSocio', 'categoriaSocio', 'nucleo']);

        $sezioni = [
            'esportato_at' => now()->toIso8601String(),
            'associazione' => $socio->associazione?->nome,
            'anagrafica' => $this->riga($socio, [
                'sede' => $socio->sede?->nome,
                'tipo_socio' => $socio->tipoSocio?->nome,
                'categoria' => $socio->categoriaSocio?->nome,
                'nucleo_familiare' => $socio->nucleo?->nome,
            ]),
            'campi_personalizzati' => $socio->valoriCampiPersonalizzati()->with('campo')->get()
                ->map(fn (Model $v) => ['campo' => $v->campo?->nome_campo, 'valore' => $v->valore])->all(),
            'tessere' => $this->righe($socio->tessere()->orderBy('data_emissione')->get()),
            // Lo stato segue la data di pagamento: la colonna può essere rimasta indietro
            'quote' => $socio->quote()->conAnnullate()->orderBy('anno')->get()
                ->map(fn (Quota $q) => $this->riga($q, ['stato' => $q->statoCalcolato()], ['stato']))->all(),
            'mandati_sepa' => $this->righe(MandatoSepa::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('firmato_il')->get()),
            'pagamenti_unici' => $this->pagamentiUnici('socio_id', $socio->id),
            'rimborsi_spese' => RimborsoSpese::query()->withoutGlobalScopes()->with('media')->where('socio_id', $socio->id)->orderBy('created_at')->get()
                ->map(fn (RimborsoSpese $r) => $this->riga($r, ['file_nell_archivio' => $r->media->map(fn (Media $f): array => ['percorso' => self::percorsoRimborso($r, $f), 'nome_originale' => $f->getCustomProperty('nome_originale', $f->file_name)])->values()->all()], ['deciso_da', 'media']))->all(),
            'bonifici_dei_rimborsi' => $this->righe(Bonifico::query()->withoutGlobalScopes()->where('documento_type', (new RimborsoSpese)->getMorphClass())
                ->whereIn('documento_id', RimborsoSpese::query()->withoutGlobalScopes()->select('id')->where('socio_id', $socio->id))->orderBy('created_at')->get(), ['distinta_id', 'documento_type', 'documento_id']),
            'registro_volontari' => $this->righe(VolontarioRegistro::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('numero')->get()),
            'candidature_volontari' => $this->righe(CandidaturaVolontario::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('created_at')->get()),
            // Fatte dalla segreteria per chi non ha un account: le altre sono nei dati dell'account
            'prenotazioni_eventi' => $this->prenotazioni(Prenotazione::query()->where('associazione_id', $socio->associazione_id)->whereNull('account_id')->where('socio_tutelato_id', $socio->id)),
            'prenotazioni_spazi' => PrenotazioneSpazio::query()->withoutGlobalScopes()->with(['spazio' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->orderBy('dal')->get()
                ->map(fn (PrenotazioneSpazio $p) => $this->riga($p, ['spazio' => $p->spazio?->nome], ['spazio_id', 'quota_id', 'richiedente_id']))->all(),
            'materiale' => ConsegnaMateriale::query()->withoutGlobalScopes()->with(['articolo' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->get()
                ->map(fn (ConsegnaMateriale $c) => $this->riga($c, ['articolo' => $c->articolo?->nome], ['articolo_id']))->all(),
            'documenti_firmati' => FirmaDocumento::query()->withoutGlobalScopes()->with(['richiesta' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->get()
                ->map(fn (FirmaDocumento $f) => $this->riga($f, ['documento' => $f->richiesta?->titolo], ['richiesta_id', 'codice', 'tentativi', 'codici_oggi', 'codici_il']))->all(),
            'verbali_firmati' => VerbaleFirmatario::query()->withoutGlobalScopes()->with(['verbale' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->get()
                ->map(fn (VerbaleFirmatario $f) => $this->riga($f, ['verbale' => $f->verbale?->nomeCompleto()], ['verbale_id', 'codice', 'codice_scade_il', 'tentativi', 'codici_oggi', 'codici_il']))->all(),
            'lettere_su_carta' => LetteraDestinatario::query()->withoutGlobalScopes()->with(['lettera' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->get()
                ->map(fn (LetteraDestinatario $d) => ['oggetto' => $d->lettera?->oggetto, 'preparata_il' => $d->created_at?->toIso8601String(), 'importo' => $d->importo])->all(),
            'dispositivi_notifiche' => $this->righe(IscrizionePush::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get(), ['impronta', 'p256dh', 'auth']),
            'scheda_minore' => $this->schedaMinore($socio),
            // Modalità ASD/SSD (issue #83)
            'tesseramenti_sportivi' => $this->righe($socio->tesseramentiSportivi()->withoutGlobalScopes()->orderBy('stagione')->get(), ['affiliazione_id']),
            'iscrizioni_corso' => $socio->iscrizioniCorso()->withoutGlobalScopes()->with(['corso' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()])->orderBy('data_iscrizione')->get()
                ->map(fn (IscrizioneCorso $i) => $this->riga($i, ['corso' => $i->corso?->nome], ['corso_id', 'piano_id', 'quota_id']))->all(),
            'carnet' => $socio->carnet()->withoutGlobalScopes()->with(['movimenti' => fn ($q) => $q->withoutGlobalScopes()->orderBy('created_at')])->orderBy('data_acquisto')->get()
                ->map(fn (Carnet $c) => $this->riga($c, ['movimenti' => $this->righe($c->movimenti, ['carnet_id', 'evento_id', 'presenza_sede_id', 'storno_di_id', 'registrato_da'])], ['piano_id', 'corso_id', 'quota_id']))->all(),
            'squadre' => SquadraMembro::query()->withoutGlobalScopes()->with(['squadra' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->get()
                ->map(fn (SquadraMembro $m) => $this->riga($m, ['squadra' => $m->squadra?->nome], ['squadra_id']))->all(),
            'risposte_ai_moduli' => RispostaModulo::query()->withoutGlobalScopes()->with(['modulo' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->orderBy('created_at')->get()
                ->map(fn (RispostaModulo $r) => ['modulo' => $r->modulo?->titolo, 'inviata_il' => $r->created_at?->toIso8601String(), 'risposte' => array_map(fn (array $v): array => ['domanda' => $v['etichetta'], 'risposta' => $v['valore']], array_values($r->dati)), 'informativa_accettata' => $r->informativa] + (filled($r->nota_interna) ? ['nota_interna' => $r->nota_interna] : []))->all(),
            'racconti_dei_turni' => TurnoContributo::query()->withoutGlobalScopes()->with(['turno' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->orderBy('created_at')->get()
                ->map(fn (TurnoContributo $c) => $this->riga($c, ['turno' => $c->turno?->titolo], ['turno_id']))->all(),
            'file_dei_turni' => RelazioneTurno::fileDi($socio)->map(fn (Media $f): array => ['turno' => Turno::query()->withoutGlobalScopes()->whereKey($f->model_id)->value('titolo'), 'caricato_il' => $f->created_at?->toIso8601String(), 'file_nell_archivio' => self::percorsoTurno($f)])->all(),
            'richieste_sui_dati' => $this->righe(RichiestaInteressato::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('ricevuta_il')->get()),
            'richieste_di_consultazione' => [
                ...$this->consultazioni('socio_id', $socio->id, false),
                // Di quelle fatte da chi ha la tutela solo l'esistenza: il testo è di chi l'ha scritto
                ...array_map(fn (array $r): array => array_diff_key($r, array_flip(['richiedente', 'dettagli', 'risposta'])), $this->consultazioni('socio_id', $socio->id, true)),
            ],
            'richieste_alla_segreteria' => $this->richiesteSegreteria('socio_id', $socio->id),
            'prese_visione' => $this->preseVisione('socio_id', $socio->id),
            'richieste_di_recesso' => $this->recessi('socio_id', $socio->id),
            'infortuni' => $this->infortuni($socio),
            // Solo il lavoro svolto: chi ha ricevuto il servizio è un'altra persona
            'servizi_svolti' => Intervento::query()->withoutGlobalScopes()->with(['tipo' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->orderBy('data')->get()
                ->map(fn (Intervento $i) => ['data' => $i->data->toDateString(), 'servizio' => $i->tipo?->nome, 'quantita' => $i->quantita])->all(),
            'abilitazioni' => $this->abilitazioni($socio),
            'convocazioni' => Convocato::query()->withoutGlobalScopes()->with(['convocazione' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->get()
                ->map(fn (Convocato $c) => $this->riga($c, ['gara' => $c->convocazione?->titolo, 'inizio' => $c->convocazione?->inizio?->format('Y-m-d H:i')], ['convocazione_id', 'promemoria_il']))->all(),
            // Fase 4: scheda istruttore collegata al socio, con ore e compensi
            'istruttore' => $socio->istruttori()->withoutGlobalScopes()
                ->with([
                    'ore' => fn ($q) => $q->withoutGlobalScopes()->orderBy('data'),
                    'compensi' => fn ($q) => $q->withoutGlobalScopes()->orderBy('periodo_dal'),
                    'proposteOre' => fn ($q) => $q->withoutGlobalScopes()->orderBy('data'),
                ])
                ->orderBy('created_at')->get()
                ->map(fn (Istruttore $i) => $this->riga($i, [
                    'ore' => $this->righe($i->ore, ['istruttore_id', 'corso_id', 'evento_id', 'compenso_id', 'registrato_da']),
                    'compensi' => $this->righe($i->compensi, ['istruttore_id']),
                    'ore_proposte' => $this->righe($i->proposteOre, ['istruttore_id', 'corso_id']),
                ]))->all(),
            // Fase 5: firme dei moduli pubblici (prove della firma elettronica
            // semplice), con il file dell'immagine nell'archivio
            'firme_modulo' => $socio->firmeModulo()->withoutGlobalScopes()
                ->with(['documento' => fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at')])
                ->orderBy('firmata_at')->get()
                ->map(fn (FirmaModulo $f) => $this->riga($f, [
                    'file_nell_archivio' => $f->documento !== null ? $this->percorsoDocumento($f->documento) : null,
                ], ['documento_socio_id']))->all(),
            'documenti' => $socio->documenti()->orderBy('created_at')->get()
                ->map(fn (DocumentoSocio $d) => $this->riga($d, ['file_nell_archivio' => $this->percorsoDocumento($d)]))->all(),
            'eventi' => $socio->partecipazioni()->with(['evento' => fn ($q) => $q->withoutGlobalScopes()])->get()
                ->map(fn (Model $p) => $this->riga($p, ['evento' => $p->evento?->titolo, 'data_evento' => $p->evento === null ? null : OraItaliana::istante($p->evento->data_evento)->toIso8601String()]))->all(),
            'attestati_partecipazione' => $this->righe(AttestatoPartecipazione::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('created_at')->get()),
            'cariche' => $this->righe($socio->cariche()->orderBy('inizio')->get()),
            'passaggi_di_consegne' => $this->passaggiConsegne($socio),
            'mansioni' => $socio->mansioni()->pluck('nome')->all(),
            // Senza dire chi era l'altra persona
            'sostituzioni_turni' => ScambioTurno::query()->withoutGlobalScopes()->where(fn ($q) => $q->where('sostituto_id', $socio->id)->orWhereIn('assegnazione_id', $socio->turniAssegnazioni()->select('id')))
                ->with(['assegnazione' => fn ($q) => $q->withoutGlobalScopes(), 'assegnazione.turno' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('created_at')->get()
                ->map(fn (ScambioTurno $s) => $this->riga($s, ['ruolo' => $s->sostituto_id === $socio->id ? 'sostituto' : 'cercava un sostituto', 'turno' => $s->assegnazione?->turno?->titolo, 'data' => $s->assegnazione?->turno?->data->toDateString()], ['sostituto_id', 'assegnazione_id', 'con_assegnazione_id']))->all(),
            'turni_volontariato' => $this->righe($socio->turniAssegnazioni()->get()),
            'prestiti_attrezzature' => $this->righe($socio->prestitiAttrezzature()->get()),
            'appuntamenti' => $this->chiesteDalSocio(Appuntamento::query(), 'socio_id', $socio->id, ['motivo', 'messaggio']),
            'passaggi_offerti' => $this->chiesteDalSocio(PassaggioAuto::query(), 'socio_id', $socio->id, ['partenza', 'nota', 'telefono']),
            'posti_in_auto' => $this->chiesteDalSocio(PostoAuto::query(), 'socio_id', $socio->id, ['telefono']),
            'prestiti_chiesti' => $this->chiesteDalSocio(RichiestaPrestito::query(), 'socio_id', $socio->id, ['nota', 'risposta'], ['prestito_id']),
            'viaggi_con_i_mezzi' => ViaggioMezzo::query()->withoutGlobalScopes()->with(['attrezzatura' => fn ($q) => $q->withoutGlobalScopes(), 'progetto' => fn ($q) => $q->withoutGlobalScopes()])
                ->where('socio_id', $socio->id)->orderBy('partito_il')->get()
                ->map(fn (ViaggioMezzo $v) => ['mezzo' => $v->attrezzatura?->nome, 'targa' => $v->attrezzatura?->targa, 'motivo' => $v->motivo, 'progetto' => $v->progetto?->nome, 'partito_il' => $v->partito_il->format('Y-m-d H:i'), 'km_partenza' => $v->km_partenza, 'rientrato_il' => $v->rientrato_il?->format('Y-m-d H:i'), 'km_rientro' => $v->km_rientro])->all(),
            'cessazioni' => $this->righe($socio->cessazioni()->get()),
            'domande_iscrizione' => $this->domandeIscrizione('socio_id', $socio->id),
            'richieste_modifica_dati' => $this->righe($socio->richiesteModificaDati()->get()),
            'storico_attivita' => $this->righe($socio->storicoAttivita()->orderBy('data_attivita')->get()),
            'note_interne' => collect(filled($socio->note) ? [['tipo' => 'Nota in anagrafica', 'testo' => $socio->note, 'autore' => null, 'scritta_il' => null]] : [])
                ->merge($socio->noteInterne()->withoutGlobalScopes()->with('autore:id,nome,cognome')->orderBy('created_at')->get()
                    ->map(fn (NotaSocio $n) => [
                        'tipo' => 'Nota della segreteria',
                        'testo' => $n->getAttribute('testo'),
                        'autore' => $n->nomeAutore(),
                        'scritta_il' => $n->getAttribute('created_at')?->toIso8601String(),
                    ]))
                ->values()->all(),
            'consensi' => $socio->consensi()->withoutGlobalScopes()->orderBy('created_at')->get()
                ->map(fn (Model $c) => $c->only(['testo', 'accettato', 'origine', 'documento_nome', 'created_at']))->all(),
            'email_ricevute' => $socio->emailLogs()->orderBy('sent_at')->get()
                ->map(fn (Model $e) => $e->only(['to_email', 'subject', 'status', 'sent_at']))->all(),
            // Vita associativa (issues #10, #11, #13, #14)
            'rubrica_interna' => $this->righe(RubricaScheda::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()),
            'proposte' => $this->righe(Proposta::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()),
            'dichiarazioni_interessi' => $this->righe(DichiarazioneInteressi::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()),
            'messaggi_discussioni' => DiscussioneMessaggio::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('created_at')->get()
                ->map(fn (DiscussioneMessaggio $m) => $m->only(['testo', 'created_at', 'nascosto_at']))->all(),
            'accessi' => $this->accessi($socio, 'socio'),
            // Solo quando e da dove: le chiavi non dicono niente della persona
            'passkey' => $socio->passkeys()->orderBy('created_at')->get()
                ->map(fn (Model $p) => $p->only(['name', 'created_at', 'last_used_at']))->all(),
            'accesso_esterno' => $socio->oidc_sub === null ? [] : [['servizio' => $socio->oidc_issuer, 'email' => $socio->oidc_email]],
            'account_collegati' => Account::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()
                ->map(fn (Account $a) => $this->account($a, conIntestazione: false))->all(),
        ];

        return $sezioni;
    }

    /**
     * Dati sulla salute: entrano solo se li esporta dal gestionale chi ha il
     * permesso. In ogni altro caso resta l'avviso che la scheda esiste.
     *
     * @return array<string, mixed>|null
     */
    private function schedaMinore(Socio $socio): ?array
    {
        $schede = app(SchedeMinori::class);
        $scheda = $schede->scheda($socio);
        $movimenti = $schede->movimenti($socio, null);
        if ($scheda === null && $movimenti->isEmpty()) {
            return null;
        }
        $utente = auth('web')->user();
        if (! $utente instanceof Utente || $utente->cannot('leggiSchedaMinore', $socio)) {
            return ['avviso' => 'Esiste una scheda riservata, non inclusa: il tutore la legge dal suo account e la può chiedere alla segreteria.'];
        }
        $schede->annotaAccesso($socio, $utente);

        return [
            'scheda' => $scheda === null ? null : ['compilata_da' => $scheda->compilata_da, 'aggiornata_il' => $scheda->aggiornata_il?->toIso8601String(), 'firmata_il' => $scheda->firmata_il?->toIso8601String(), 'firmata_da' => $scheda->firmata_da] + $scheda->dati,
            'entrate_uscite' => $movimenti->map(fn (MovimentoIngresso $m): array => ['quando' => $m->registrato_il?->toIso8601String(), 'tipo' => $m->tipo, 'con_chi' => $m->con_chi])->all(),
        ];
    }

    /**
     * Dati sulla salute: solo a chi ha il permesso, con traccia di chi li prende.
     *
     * @return list<array<string, mixed>>
     */
    private function infortuni(Socio $socio): array
    {
        $utente = auth('web')->user();

        return Sinistro::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->orderBy('accaduto_il')->get()
            ->map(function (Sinistro $s) use ($utente): array {
                if (! $utente instanceof Utente || $utente->cannot('view', $s)) {
                    return ['avviso' => 'Esiste una scheda riservata su un infortunio, non inclusa: si può chiedere all\'amministratore.'];
                }
                activity('accessi')->causedBy($utente)->performedOn($s)->event('esportato')->log('Scheda di un infortunio esportata');

                // I testimoni sono altre persone
                return $this->riga($s, Arr::except($s->dati, ['testimoni']), ['polizza_id', 'protocollo_id', 'registrato_da']);
            })->values()->all();
    }

    /**
     * Dei controlli riservati (casellario) solo l'avviso, senza il permesso.
     *
     * @return list<array<string, mixed>>
     */
    private function abilitazioni(Socio $socio): array
    {
        $utente = auth('web')->user();
        $vede = $utente instanceof Utente && $utente->can('riservate', Abilitazione::class);

        return Abilitazione::query()->withoutGlobalScopes()->with(['tipo' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->get()
            ->map(fn (Abilitazione $a) => $vede || $a->tipo?->riservata === false
                ? $this->riga($a, ['abilitazione' => $a->tipo?->nome], ['tipo_id', 'istruttore_id', 'promemoria'])
                : ['avviso' => 'Esiste un controllo riservato, non incluso: si può chiedere all\'amministratore.'])
            ->values()->all();
    }

    /**
     * @param  Builder<Prenotazione>  $prenotazioni
     * @return array<int, array<string, mixed>>
     */
    private function prenotazioni(Builder $prenotazioni): array
    {
        return $prenotazioni->withoutGlobalScopes()->with(['evento' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('created_at')->get()
            ->map(fn (Prenotazione $p) => $this->riga($p, [
                'evento' => $p->evento?->titolo,
                'data_evento' => $p->evento === null ? null : OraItaliana::istante($p->evento->data_evento)->toIso8601String(),
                'luogo' => $p->evento?->luogo,
                'tariffe' => $p->righe()->withoutGlobalScopes()->get()->map->only(['nome', 'prezzo', 'quantita'])->all(),
                'partecipanti' => $p->partecipanti()->withoutGlobalScopes()->get()->map(fn (PrenotazionePartecipante $c) => ['data_nascita' => $c->data_nascita?->toDateString()] + $this->riga($c, [], ['prenotazione_id']))->all(),
                'acconto_e_saldo' => $p->pagamenti()->withoutGlobalScopes()->get()->map->only(['tipo', 'importo', 'entro', 'pagato_at'])->all(),
                'rimborsi' => $p->rimborsi()->withoutGlobalScopes()->get()->map->only(['importo', 'stato', 'metodo', 'rimborsato_il'])->all(),
            ], ['qr_token', 'gateway_transaction_id', 'checkin_utente_id', 'approvata_da']))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function account(Account $account, bool $conIntestazione = true): array
    {
        $dati = [
            'profilo' => $this->riga($account, ['socio_collegato' => $account->socio_id !== null]),
            'prenotazioni' => $this->prenotazioni($account->prenotazioni()->getQuery()),
            'pagamenti_unici' => $this->pagamentiUnici('account_id', $account->id),
            'tutele' => $this->tutele($account),
            'pagamenti_per_chi_tutela' => $this->pagamentiInTutela($account),
            'richieste_iscrizione' => $this->domandeIscrizione('account_id', $account->id),
            'richieste_di_consultazione' => $this->consultazioni('account_id', $account->id),
            'richieste_alla_segreteria' => $this->richiesteSegreteria('account_id', $account->id),
            'appuntamenti' => $this->chiesteDalSocio(Appuntamento::query(), 'account_id', $account->id, ['motivo', 'messaggio']),
            'passaggi_offerti' => $this->chiesteDalSocio(PassaggioAuto::query(), 'account_id', $account->id, ['partenza', 'nota', 'telefono']),
            'posti_in_auto' => $this->chiesteDalSocio(PostoAuto::query(), 'account_id', $account->id, ['telefono']),
            'prestiti_chiesti' => $this->chiesteDalSocio(RichiestaPrestito::query(), 'account_id', $account->id, ['nota', 'risposta'], ['prestito_id']),
            'prese_visione' => $this->preseVisione('account_id', $account->id),
            'richieste_di_recesso' => $this->recessi('account_id', $account->id),
            'accessi' => $this->accessi($account, 'account'),
        ];

        if (! $conIntestazione) {
            return $dati;
        }

        return [
            'esportato_at' => now()->toIso8601String(),
            'associazione' => $account->associazione?->nome,
        ] + $dati;
    }

    /**
     * I minorenni seguiti dall'account. Chi non lo è più resta senza nome: dei
     * suoi dati risponde chi lo tutela oggi.
     *
     * @return list<array<string, mixed>>
     */
    private function tutele(Account $account): array
    {
        $valide = Tutela::attivePer($account)->pluck('id')->all();

        return Tutela::query()->withoutGlobalScopes()->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])->where('account_id', $account->id)->orderBy('valida_dal')->get()
            ->map(fn (Tutela $t): array => [
                'minorenne' => in_array($t->id, $valide, true) ? $t->socio?->nome_completo : null,
                'valida_dal' => $t->valida_dal->toDateString(),
                'valida_al' => $t->valida_al?->toDateString(),
                'verificata_il' => $t->verificata_at->toIso8601String(),
                'revocata_il' => $t->revocata_at?->toIso8601String(),
            ])->values()->all();
    }

    /**
     * Quote e prenotazioni pagate per un minorenne: le stesse che l'account
     * vede tra le sue ricevute, anche quando la tutela è finita.
     *
     * @return list<array<string, mixed>>
     */
    private function pagamentiInTutela(Account $account): array
    {
        $quote = Quota::query()->withoutGlobalScopes()->pagateInTutelaDa($account)->orderBy('data_pagamento')->get()
            ->map(fn (Quota $q): array => ['tipo' => 'quota', 'descrizione' => $q->etichettaCategoria(), 'anno' => $q->anno, 'importo' => $q->importo, 'metodo' => $q->metodo_pagamento, 'data' => $q->data_pagamento?->toDateString()]);
        $prenotazioni = Prenotazione::query()->withoutGlobalScopes()->pagateDa($account)->whereNotNull('prenotazioni.socio_tutelato_id')
            ->with(['evento' => fn ($q) => $q->withoutGlobalScopes(), 'pagamenti' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('prenotazioni.created_at')->get()
            ->map(fn (Prenotazione $p): array => ['tipo' => 'prenotazione', 'descrizione' => $p->evento?->titolo, 'codice' => $p->codice, 'importo' => number_format($p->versato(), 2, '.', ''), 'data' => ($p->pagata_at ?? $p->pagamenti->max('pagato_at'))?->toIso8601String()]);

        return [...$quote->all(), ...$prenotazioni->all()];
    }

    /**
     * Solo quelli incassati: le quote di ognuno sono nella scheda della persona.
     *
     * @return list<array<string, mixed>>
     */
    private function pagamentiUnici(string $colonna, string $id): array
    {
        return PagamentoCumulativo::query()->withoutGlobalScopes()->with(['righe' => fn ($q) => $q->withoutGlobalScopes()])->where($colonna, $id)->whereNotNull('incassato_il')->orderBy('incassato_il')->get()
            ->map(fn (PagamentoCumulativo $p): array => ['codice' => $p->codice, 'importo' => $p->importo, 'metodo' => $p->gateway, 'data' => $p->incassato_il?->toIso8601String(), 'voci' => $p->righe->map->only(['descrizione', 'importo'])->all()])->values()->all();
    }

    /**
     * Il motivo scritto da chi ha la tutela esce solo con i suoi dati.
     *
     * @return list<array<string, mixed>>
     */
    private function recessi(string $colonna, string $id): array
    {
        return RichiestaRecesso::query()->withoutGlobalScopes()->where($colonna, $id)->orderBy('created_at')->get()
            ->map(fn (RichiestaRecesso $r): array => $this->riga($r, [], $r->da_tutore && $colonna === 'socio_id' ? ['cessazione_id', 'ritirata_da', 'richiedente', 'motivo'] : ['cessazione_id', 'ritirata_da']))->values()->all();
    }

    /**
     * Cose chieste dai soci (ChiestaDaUnSocio): le parole scambiate con chi ha
     * la tutela escono solo con i suoi dati.
     *
     * @param  Builder<covariant Model>  $richieste
     * @param  list<string>  $parole
     * @param  list<string>  $esclusi
     * @return list<array<string, mixed>>
     */
    private function chiesteDalSocio(Builder $richieste, string $colonna, string $id, array $parole, array $esclusi = []): array
    {
        // L'ora di un appuntamento è scritta come ora italiana: senza fuso uscirebbe spostata
        $ore = fn (Model $r): array => $r instanceof Appuntamento
            ? ['inizio' => OraItaliana::istante($r->inizio)->toIso8601String(), 'fine' => OraItaliana::istante($r->fine)->toIso8601String()]
            : [];

        return $richieste->withoutGlobalScopes()->where($colonna, $id)->orderBy('created_at')->get()
            ->map(fn (Model $r): array => $ore($r) + $this->riga($r, [], $r->getAttribute('da_tutore') && $colonna === 'socio_id' ? [...$esclusi, ...$parole] : $esclusi))->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function preseVisione(string $colonna, string $id): array
    {
        return PresaVisione::query()->withoutGlobalScopes()->with(['versione' => fn ($q) => $q->withoutGlobalScopes()])->where($colonna, $id)->orderBy('confermata_at')->get()
            ->map(fn (PresaVisione $p): array => ['testo' => $p->versione?->titolo, 'versione' => $p->versione?->numero, 'confermata_il' => $p->confermata_at->toIso8601String(), 'modo' => $p->modo])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function consultazioni(string $colonna, string $id, ?bool $daTutore = null): array
    {
        return $this->righe(RichiestaConsultazione::query()->withoutGlobalScopes()->where($colonna, $id)
            ->when($daTutore !== null, fn ($q) => $q->where('da_tutore', $daTutore))->orderBy('created_at')->get(), ['verbale_id', 'gestita_da']);
    }

    /**
     * Quello che ha scritto chi ha la tutela esce solo con i suoi dati.
     *
     * @return list<array<string, mixed>>
     */
    private function richiesteSegreteria(string $colonna, string $id): array
    {
        return RichiestaSegreteria::query()->withoutGlobalScopes()->with(['messaggi' => fn ($q) => $q->withoutGlobalScopes(), 'messaggi.media'])->where($colonna, $id)->orderBy('created_at')->get()
            ->map(fn (RichiestaSegreteria $r): array => $r->da_tutore && $colonna === 'socio_id'
                ? ['argomento' => RichiestaSegreteria::ARGOMENTI[$r->argomento] ?? $r->argomento, 'stato' => $r->stato, 'inviata_il' => $r->created_at?->toIso8601String(), 'scritta_da' => 'chi ha la tutela']
                : ['argomento' => RichiestaSegreteria::ARGOMENTI[$r->argomento] ?? $r->argomento, 'oggetto' => $r->oggetto, 'stato' => $r->stato, 'inviata_il' => $r->created_at?->toIso8601String(), 'messaggi' => $r->messaggi->map(fn (MessaggioSegreteria $m): array => [
                    'autore' => $m->dalla_segreteria ? 'Segreteria' : $m->autore, 'scritto_il' => $m->created_at?->toIso8601String(), 'testo' => $m->testo, 'file_nell_archivio' => ($file = $m->allegato()) === null ? null : self::percorsoAllegato($m, $file),
                ])->all()])->values()->all();
    }

    /**
     * Le voci che riguardano la persona. Incarichi, contatti e richieste possono
     * nominare altri: di quelli esce solo quanti sono.
     *
     * @return list<array<string, mixed>>
     */
    private function passaggiConsegne(Socio $socio): array
    {
        return PassaggioConsegne::query()->withoutGlobalScopes()->with(['voci' => fn ($q) => $q->withoutGlobalScopes()])->where('socio_id', $socio->id)->orderBy('data')->get()
            ->map(function (PassaggioConsegne $p): array {
                [$sue, $altre] = $p->voci->partition(fn (VocePassaggioConsegne $v): bool => in_array($v->tipo, ['accesso', 'prestito', 'materiale', 'firma', VocePassaggioConsegne::ALTRO], true));

                return $this->riga($p, [
                    'voci' => $sue->map(fn (VocePassaggioConsegne $v): array => ['cosa' => $v->titolo, 'dettaglio' => $v->dettaglio, 'esito' => VocePassaggioConsegne::ESITI[$v->esito] ?? $v->esito])->values()->all(),
                    'altri_incarichi' => $altre->count(),
                ], ['utente_id', 'chiuso_da', 'voci']);
            })->values()->all();
    }

    public static function percorsoRimborso(RimborsoSpese $rimborso, Media $file): string
    {
        return 'rimborsi/'.$rimborso->id.'/'.$file->file_name;
    }

    public static function percorsoTurno(Media $file): string
    {
        return 'turni/'.$file->model_id.'/'.$file->file_name;
    }

    public static function percorsoAllegato(MessaggioSegreteria $messaggio, Media $file): string
    {
        return 'segreteria/'.$messaggio->id.'/'.$file->file_name;
    }

    /**
     * Utente dello staff: il suo profilo, da dove è entrato e quando. Il lavoro
     * svolto nel gestionale è dell'associazione e non ne fa parte.
     *
     * @return array<string, mixed>
     */
    public function utente(Utente $utente): array
    {
        return [
            'esportato_at' => now()->toIso8601String(),
            'associazione' => $utente->associazione?->nome,
            'profilo' => $utente->only(['nome', 'cognome', 'email', 'ruolo', 'last_login', 'created_at', 'aspetto']) + [
                'ruoli' => $utente->getRoleNames()->map(RuoliAssociazione::label(...))->all(),
                'doppio_fattore_attivo' => $utente->hasEnabledTwoFactorAuthentication(),
                'doppio_fattore_chiesto_dal' => $utente->obbligo_2fa_dal,
                'scheda_socio_collegata' => $utente->socio_id !== null,
            ],
            'dispositivi' => SessioneStaff::query()->di($utente)->orderBy('created_at')->get()
                ->map(fn (SessioneStaff $s): array => $s->only(['descrizione', 'ip', 'created_at', 'ultimo_uso_at', 'chiusa_il']))->all(),
            'accessi' => $this->accessi($utente, 'web'),
        ];
    }

    /**
     * Quando e da dove è entrata la persona (LogPulisci::MESI_ACCESSI).
     *
     * @return list<array<string, mixed>>
     */
    private function accessi(Model $persona, string $guard): array
    {
        return Accesso::allTenants()->where('guard', $guard)->where('autenticabile_type', $persona->getMorphClass())
            ->where('autenticabile_id', $persona->getKey())->orderBy('created_at')->get()
            ->map(fn (Accesso $a): array => $a->only(['esito', 'ip', 'user_agent', 'created_at']))->values()->all();
    }

    /** Percorso del documento caricato dentro l'archivio ZIP. */
    public function percorsoDocumento(DocumentoSocio $documento): string
    {
        $nome = preg_replace('/[^\w.\- ]+/u', '_', (string) $documento->nome_file) ?: 'documento';

        return 'documenti/'.$documento->id.'-'.$nome;
    }

    /**
     * @param  Collection<int, covariant Model>  $modelli
     * @param  list<string>  $esclusi
     * @return list<array<string, mixed>>
     */
    private function righe(Collection $modelli, array $esclusi = []): array
    {
        return $modelli->map(fn (Model $m) => $this->riga($m, [], $esclusi))->values()->all();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  list<string>  $esclusi
     * @return array<string, mixed>
     */
    private function riga(Model $modello, array $extra = [], array $esclusi = []): array
    {
        $attributi = array_filter(
            $modello->attributesToArray(),
            fn (string $chiave) => ! in_array($chiave, [...self::ESCLUSI, ...$esclusi], true)
                && ! str_contains($chiave, 'token')
                && ! str_contains($chiave, 'password')
                && ! str_ends_with($chiave, '_hash'),
            ARRAY_FILTER_USE_KEY,
        );

        return $attributi + $extra;
    }

    /**
     * Domande di iscrizione con le sedute che le hanno decise.
     *
     * @return list<array<string, mixed>>
     */
    private function domandeIscrizione(string $colonna, string $id): array
    {
        return RichiestaIscrizione::query()->withoutGlobalScopes()->where($colonna, $id)
            ->with(['sedute' => fn ($q) => $q->withoutGlobalScopes(), 'sedute.seduta' => fn ($q) => $q->withoutGlobalScopes()])->get()
            ->map(fn (RichiestaIscrizione $r) => $this->riga($r, [
                'sedute' => $r->sedute->map(fn (CandidatoSeduta $c): array => ['delibera' => $c->seduta?->delibera_numero, 'esito' => $c->esito, 'motivo' => $c->motivo, 'voti' => $c->seduta === null ? null : $c->voti($c->seduta)])->all(),
            ], ['gestita_da']))->values()->all();
    }
}
