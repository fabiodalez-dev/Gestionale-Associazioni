<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\IscrizioneCorsoPeriodo;
use App\Models\IscrizioneCorsoServizio;
use App\Models\PeriodoCorso;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\ServizioCorso;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Asd\IscrizioneCorsoNotification;
use App\Services\Calendario\CalendarioAperture;
use App\Services\EventiVita\SerieEventiService;
use App\Services\Pagamenti\PaymentService;
use App\Support\OraItaliana;
use App\Support\ParolaDocente;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Corsi e centri estivi (modalità ASD/SSD, issue #83): lezioni come serie
 * di eventi, iscrizioni con capienza e lista d'attesa, quota del corso.
 *
 * Le lezioni sono eventi con corso_id, riservati ai soci e senza
 * prenotazioni: non compaiono nel catalogo pubblico e l'elenco eventi le
 * nasconde finché non si chiede di vederle. Il check-in di una lezione
 * scala il carnet (CarnetService).
 *
 * Capienza: l'iscrizione blocca la riga del corso, così due iscrizioni
 * contemporanee non superano i posti; oltre la capienza si va in lista
 * d'attesa, e un ritiro promuove il primo in attesa.
 *
 * Fase 7: un piano a periodo può dividere la quota in rate (scadenze una
 * ogni N mesi dall'inizio) e all'iscrizione si scelgono i servizi
 * opzionali del corso (mensa, pre/post orario…), che si sommano alla quota.
 *
 * Piani a cadenza (fatturazione mensile o trimestrale): una quota per ogni
 * mese o trimestre del corso, dal periodo in cui comincia l'iscrizione (chi
 * si iscrive tardi non paga i mesi passati); vedi scadenzario(). Le
 * scadenze calcolate che cadono in un giorno di chiusura slittano al primo
 * giorno aperto, come le altre quote generate dall'app.
 *
 * Centri estivi a periodi datati (PeriodoCorso: settimane o turni, anche
 * non contigui): all'iscrizione si scelgono i periodi, con prezzo e date
 * congelati sull'iscrizione; i posti si contano per periodo (vuoti =
 * illimitati) e la lista d'attesa promuove la prima iscrizione i cui
 * periodi hanno tutti un posto. Una volta pagata, l'iscrizione cambia
 * periodi solo se il totale resta lo stesso (modificaPeriodi).
 */
class CorsiService
{
    /** Importo massimo di una quota (colonna decimal 10,2). */
    public const IMPORTO_MASSIMO = 99_999_999.99;

    /** Quote tolte dall'ultimo ritiro fatto con cambiaStato (per il messaggio). */
    private int $quoteTolteAlRitiro = 0;

    public function __construct(
        private readonly SerieEventiService $serie,
        private readonly CarnetService $carnet,
        private readonly QuoteAttivitaSportive $quote,
        private readonly CalendarioAperture $calendario,
        private readonly PeriodiCentroEstivo $periodiCentro,
    ) {}

    /**
     * Una serie settimanale di lezioni: dalla data della prima lezione fino
     * a $finoAl, alla stessa ora (massimo SerieEventiService::MAX_OCCORRENZE).
     * L'istruttore (fase 4), se indicato, deve essere assegnato al corso;
     * vuoto = le lezioni contano per tutti gli istruttori del corso.
     *
     * @return list<Evento>
     */
    public function creaLezioni(Corso $corso, CarbonInterface $primaLezione, string $oraFine, CarbonInterface $finoAl, ?string $luogo = null, ?string $istruttoreId = null): array
    {
        if ($istruttoreId !== null && ! $corso->assegnazioniIstruttori()->withoutGlobalScopes()->where('istruttore_id', $istruttoreId)->exists()) {
            throw ValidationException::withMessages(['istruttore_id' => ParolaDocente::in('L\'istruttore scelto non è assegnato al corso.')]);
        }

        $fine = Carbon::parse($primaLezione->toDateString().' '.$oraFine);
        if ($fine->lte($primaLezione)) {
            throw ValidationException::withMessages(['ora_fine' => 'L\'ora di fine deve essere dopo l\'ora di inizio.']);
        }

        return $this->serie->creaSerie([
            'associazione_id' => $corso->associazione_id,
            'sede_id' => $corso->sede_id,
            'corso_id' => $corso->id,
            'istruttore_id' => $istruttoreId,
            'titolo' => $corso->nome,
            'descrizione' => $corso->descrizione,
            'data_evento' => $primaLezione->toDateTimeString(),
            'data_fine' => $fine->toDateTimeString(),
            'luogo' => $luogo,
            'stato_pubblicazione' => Evento::STATO_PUBBLICATO,
            'capienza' => $corso->capienza,
            'solo_soci' => true,
            'iscrizioni_aperte' => false,
            'lista_attesa_attiva' => false,
        ], SerieEventiService::FREQUENZA_SETTIMANALE, $finoAl->copy()->endOfDay());
    }

    /**
     * Iscrive il socio al corso. Oltre la capienza l'iscrizione va in lista
     * d'attesa (senza quota). Con un piano a periodo la quota copre $periodi
     * periodi dal giorno di inizio; con un piano carnet nasce il carnet (con
     * la sua quota). Un secondo invio per lo stesso socio è rifiutato.
     * I servizi opzionali scelti (del corso, attivi) si salvano con nome e
     * prezzo del momento e si aggiungono alla quota.
     * Un centro estivo con periodi datati chiede i periodi ($periodiScelti,
     * almeno uno, senza piano): la quota è la somma dei loro prezzi più i
     * servizi (quelli a periodo per ogni periodo scelto); se uno dei periodi
     * è al completo l'iscrizione va in lista d'attesa. Un'iscrizione online
     * ($online) a un corso con approvazione resta da valutare: senza posto e
     * senza quote finché la segreteria non decide.
     *
     * @param  iterable<ServizioCorso|string>  $servizi  servizi o loro id
     * @param  iterable<PeriodoCorso|string>  $periodiScelti  periodi o loro id
     */
    public function iscrivi(
        Corso $corso,
        Socio $socio,
        ?PianoAbbonamento $piano = null,
        ?CarbonInterface $dataInizio = null,
        int $periodi = 1,
        bool $generaQuota = true,
        ?string $note = null,
        ?Utente $operatore = null,
        iterable $servizi = [],
        iterable $periodiScelti = [],
        bool $online = false,
    ): IscrizioneCorso {
        if ($socio->associazione_id !== $corso->associazione_id) {
            throw ValidationException::withMessages(['socio_id' => 'Socio non trovato.']);
        }
        if ($socio->stato === Socio::STATO_NON_AMMESSO) {
            throw ValidationException::withMessages(['socio_id' => 'Questa persona non è stata ammessa: non si può iscrivere a un corso.']);
        }
        if ($piano !== null && $piano->corso_id !== null && $piano->corso_id !== $corso->id) {
            throw ValidationException::withMessages(['piano_id' => 'Il piano scelto è di un altro corso.']);
        }
        if ($corso->stato === Corso::STATO_ARCHIVIATO) {
            throw ValidationException::withMessages(['socio_id' => 'Il corso è archiviato: non accetta iscrizioni.']);
        }

        $dataInizio ??= $corso->data_inizio !== null && $corso->data_inizio->gt(OraItaliana::giorno()) ? $corso->data_inizio : OraItaliana::giorno();

        if ($piano !== null && $piano->aCadenza()) {
            $periodi = count($this->scadenzarioOppureErrore($corso, $piano, $dataInizio));
        }

        try {
            return DB::transaction(function () use ($corso, $socio, $piano, $dataInizio, $periodi, $generaQuota, $note, $operatore, $servizi, $periodiScelti, $online): IscrizioneCorso {
                // Lock sulla riga del corso: le iscrizioni concorrenti si
                // mettono in fila e il conteggio dei posti è quello vero;
                // capienza e stato si leggono dalla riga bloccata
                $corso = Corso::query()->withoutGlobalScopes()->whereKey($corso->id)->lockForUpdate()->first()
                    ?? throw ValidationException::withMessages(['socio_id' => 'Corso non trovato.']);
                if ($corso->stato === Corso::STATO_ARCHIVIATO) {
                    throw ValidationException::withMessages(['socio_id' => 'Il corso è archiviato: non accetta iscrizioni.']);
                }

                // Servizi riletti nella transazione con un lock condiviso: un
                // servizio tolto dal listino nel frattempo non passa, e non si
                // può togliere mentre l'iscrizione lo registra
                $serviziScelti = $this->serviziDelCorso($corso, $servizi);

                // Periodi datati (centro estivo): riletti sotto il lock del
                // corso, come i posti che occupano
                $periodiCorso = $this->periodiCentro->delCorso($corso, $periodiScelti);
                $finePeriodi = null;
                if ($periodiCorso->isNotEmpty() || $this->periodiCentro->haPeriodi($corso)) {
                    if ($periodiCorso->isEmpty()) {
                        throw ValidationException::withMessages(['periodi' => 'Scegli almeno un periodo del centro estivo.']);
                    }
                    if ($piano !== null) {
                        throw ValidationException::withMessages(['piano_id' => 'Con i periodi il prezzo è quello dei periodi scelti: lascia vuoto il piano.']);
                    }
                    $periodi = $periodiCorso->count();
                    [$dataInizio, $finePeriodi] = self::estremi($periodiCorso);
                }
                $this->controllaImporto($piano, $periodi, $serviziScelti, (float) $periodiCorso->sum(fn (PeriodoCorso $p): float => (float) $p->prezzo));

                $esistente = IscrizioneCorso::query()->withoutGlobalScopes()
                    ->where('corso_id', $corso->id)
                    ->where('socio_id', $socio->id)
                    ->first();
                if ($esistente !== null && $online && $esistente->stato === IscrizioneCorso::STATO_RITIRATA) {
                    // Una richiesta non accettata si può rifare; chi ha già frequentato passa dalla segreteria
                    if ($esistente->attivata_at !== null) {
                        throw ValidationException::withMessages(['socio_id' => 'L\'iscrizione a questo corso è stata ritirata: per tornare scrivi alla segreteria.']);
                    }
                    $esistente->delete();
                    $esistente = null;
                }
                if ($esistente !== null) {
                    throw ValidationException::withMessages([
                        'socio_id' => $socio->nome_completo.' è già iscritto al corso ('.mb_strtolower($esistente->etichettaStato()).').',
                    ]);
                }

                $inAttesa = $periodiCorso->isNotEmpty()
                    ? $this->periodiCentro->alCompleto($periodiCorso)->isNotEmpty()
                    : $this->postiEsauriti($corso);

                $daApprovare = $online && $corso->iscrizioni_approvazione;

                $iscrizione = IscrizioneCorso::query()->create([
                    'associazione_id' => $corso->associazione_id,
                    'corso_id' => $corso->id,
                    'socio_id' => $socio->id,
                    'piano_id' => $piano?->id,
                    'stato' => match (true) {
                        $daApprovare => IscrizioneCorso::STATO_IN_APPROVAZIONE,
                        $inAttesa => IscrizioneCorso::STATO_LISTA_ATTESA,
                        default => IscrizioneCorso::STATO_ATTIVA,
                    },
                    'online' => $online,
                    'data_iscrizione' => OraItaliana::oggi()->toDateString(),
                    'data_inizio' => $dataInizio->toDateString(),
                    'data_fine' => ($finePeriodi ?? $this->fineCopertura($corso, $piano, $dataInizio, $periodi))?->toDateString(),
                    'periodi' => max(1, $periodi),
                    'genera_quota' => $generaQuota,
                    'note' => $note,
                ]);

                foreach ($serviziScelti as $servizio) {
                    IscrizioneCorsoServizio::query()->create([
                        'associazione_id' => $corso->associazione_id,
                        'iscrizione_id' => $iscrizione->id,
                        'servizio_id' => $servizio->id,
                        'nome' => $servizio->nome,
                        'prezzo' => $servizio->prezzo,
                        'per_periodo' => $servizio->per_periodo,
                    ]);
                }
                $this->registraPeriodi($iscrizione, $periodiCorso);

                if (! $inAttesa && ! $daApprovare) {
                    $this->attivaPiano($iscrizione, $corso, $socio, $piano, $periodi, $generaQuota, $operatore);
                }
                $this->avvisa($iscrizione, $corso);

                return $iscrizione;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['socio_id' => $socio->nome_completo.' è già iscritto al corso.']);
        }
    }

    /**
     * Cambio di stato dell'iscrizione. Un ritiro libera il posto e promuove
     * il primo in lista d'attesa (la sospensione tiene il posto) e toglie
     * le quote non pagate dei periodi non ancora cominciati, che una
     * riattivazione addebita di nuovo; il passaggio manuale da lista
     * d'attesa ad attiva rispetta la capienza.
     * Restituisce l'iscrizione promossa, se c'è.
     */
    public function cambiaStato(IscrizioneCorso $iscrizione, string $stato, ?Utente $operatore = null): ?IscrizioneCorso
    {
        if (! array_key_exists($stato, IscrizioneCorso::STATI)) {
            throw ValidationException::withMessages(['stato' => 'Stato non valido.']);
        }
        $this->quoteTolteAlRitiro = 0;

        return DB::transaction(function () use ($iscrizione, $stato, $operatore): ?IscrizioneCorso {
            /** @var Corso $corso */
            $corso = Corso::query()->withoutGlobalScopes()->withTrashed()->whereKey($iscrizione->corso_id)->lockForUpdate()->firstOrFail();
            /** @var IscrizioneCorso $bloccata */
            $bloccata = IscrizioneCorso::query()->withoutGlobalScopes()->whereKey($iscrizione->id)->firstOrFail();

            $precedente = $bloccata->stato;
            if ($precedente === $stato) {
                return null;
            }
            if ($stato === IscrizioneCorso::STATO_IN_APPROVAZIONE) {
                throw ValidationException::withMessages(['stato' => 'Solo una richiesta online nasce da approvare.']);
            }

            $occupava = in_array($precedente, IscrizioneCorso::STATI_OCCUPANO_POSTO, true);
            $occupera = in_array($stato, IscrizioneCorso::STATI_OCCUPANO_POSTO, true);
            // Prendere il posto fa nascere la quota: come per iscrivi(), non per chi non è stato ammesso
            if ($occupera && (! $occupava || $bloccata->attivata_at === null)
                && Socio::query()->withoutGlobalScopes()->whereKey($bloccata->socio_id)->where('stato', Socio::STATO_NON_AMMESSO)->exists()) {
                throw ValidationException::withMessages(['stato' => 'Questa persona non è stata ammessa: non può prendere un posto nel corso.']);
            }
            if (! $occupava && $occupera) {
                $this->controllaPosto($corso, $bloccata);
            }

            $bloccata->forceFill(['stato' => $stato])->save();
            // Riattivata a termine passato: riparte il tempo per pagare
            $nuovoTermine = $stato === IscrizioneCorso::STATO_ATTIVA && $bloccata->paga_entro?->isPast();
            if ($nuovoTermine) {
                $bloccata->forceFill(['paga_entro' => $this->termine($bloccata, $corso)])->save();
            }

            if ($stato === IscrizioneCorso::STATO_RITIRATA) {
                $this->togliQuoteAlRitiro($bloccata, $corso);
            }

            // Primo posto dell'iscrizione (dalla lista d'attesa, anche dopo
            // un ritiro): nasce ora la quota (o il carnet). Una
            // riattivazione tiene quelli già generati e addebita di nuovo
            // quello che il ritiro aveva tolto
            if ($occupera && $bloccata->attivata_at === null) {
                $this->attivaDaListaAttesa($bloccata, $corso, $operatore);
            } elseif ($occupera && ! $occupava) {
                $this->riaddebitaDopoRitiro($bloccata, $corso);
            }
            if ($nuovoTermine || in_array($precedente, [IscrizioneCorso::STATO_IN_APPROVAZIONE, IscrizioneCorso::STATO_LISTA_ATTESA], true)
                || ($precedente === IscrizioneCorso::STATO_RITIRATA && $stato === IscrizioneCorso::STATO_ATTIVA)) {
                $this->avvisa($bloccata, $corso);
            } elseif ($this->preparaLink($bloccata)) {
                // La quota è nata mentre l'iscrizione era sospesa: il link non era mai partito
                $this->avvisa($bloccata, $corso);
            }
            $iscrizione->setRawAttributes($bloccata->getAttributes(), true);

            if ($occupava && ! $occupera) {
                return $this->promuoviPrimoInAttesa($corso, $operatore);
            }

            return null;
        });
    }

    /**
     * Elimina un'iscrizione inserita per errore. Se occupava un posto, il
     * posto liberato va al primo in lista d'attesa, come per un ritiro.
     * Rifiutata se l'iscrizione ha una quota (o una rata): la quota
     * resterebbe senza corso (fuori, per esempio, dalla base dei compensi
     * degli istruttori).
     * Si segna come ritirata, oppure si elimina prima la quota. Restituisce
     * l'iscrizione promossa.
     */
    public function elimina(IscrizioneCorso $iscrizione, ?Utente $operatore = null): ?IscrizioneCorso
    {
        return DB::transaction(function () use ($iscrizione, $operatore): ?IscrizioneCorso {
            /** @var Corso $corso */
            $corso = Corso::query()->withoutGlobalScopes()->withTrashed()->whereKey($iscrizione->corso_id)->lockForUpdate()->firstOrFail();
            $bloccata = IscrizioneCorso::query()->withoutGlobalScopes()->whereKey($iscrizione->id)->first();
            if ($bloccata === null) {
                return null;
            }

            $haQuote = ($bloccata->quota_id !== null && Quota::ovunque()->conAnnullate()->whereKey($bloccata->quota_id)->exists())
                || Quota::ovunque()->conAnnullate()
                    ->where('riferimento_type', $bloccata->getMorphClass())
                    ->where('riferimento_id', $bloccata->id)
                    ->exists();
            if ($haQuote) {
                throw ValidationException::withMessages([
                    'iscrizione' => 'L\'iscrizione ha una quota: segnala come ritirata, oppure elimina prima la quota dalle quote.',
                ]);
            }

            $occupava = in_array($bloccata->stato, IscrizioneCorso::STATI_OCCUPANO_POSTO, true);
            $bloccata->delete();

            return $occupava ? $this->promuoviPrimoInAttesa($corso, $operatore) : null;
        });
    }

    /**
     * Unione di due soci duplicati iscritti allo stesso corso (unique
     * corso/socio): resta una sola iscrizione, del principale. Si tiene
     * quella che occupa un posto (a parità, quella del principale); le
     * quote dell'altra passano su quella tenuta, così nessuna quota resta
     * collegata a un'iscrizione che non c'è più. Se si libera un posto lo
     * prende il primo in lista d'attesa. Restituisce le iscrizioni unite.
     */
    public function unisciIscrizioniDoppie(Socio $principale, Socio $duplicato, ?Utente $operatore = null): int
    {
        $doppie = IscrizioneCorso::query()->withoutGlobalScopes()
            ->where('associazione_id', $principale->associazione_id)
            ->where('socio_id', $duplicato->id)
            ->whereIn('corso_id', IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->select('corso_id'))
            ->get();

        foreach ($doppie as $delDuplicato) {
            DB::transaction(function () use ($delDuplicato, $principale, $operatore): void {
                /** @var Corso $corso */
                $corso = Corso::query()->withoutGlobalScopes()->withTrashed()->whereKey($delDuplicato->corso_id)->lockForUpdate()->firstOrFail();
                /** @var IscrizioneCorso $delPrincipale */
                $delPrincipale = IscrizioneCorso::query()->withoutGlobalScopes()
                    ->where('corso_id', $corso->id)->where('socio_id', $principale->id)->firstOrFail();

                $occupa = fn (IscrizioneCorso $i): bool => in_array($i->stato, IscrizioneCorso::STATI_OCCUPANO_POSTO, true);
                [$tenuta, $tolta] = $occupa($delDuplicato) && ! $occupa($delPrincipale)
                    ? [$delDuplicato, $delPrincipale]
                    : [$delPrincipale, $delDuplicato];
                $liberaPosto = $occupa($tolta) && $occupa($tenuta);

                // Le quote dell'iscrizione tolta restano al corso, su quella tenuta
                Quota::ovunque()->conAnnullate()
                    ->where('riferimento_type', $tolta->getMorphClass())
                    ->where('riferimento_id', $tolta->id)
                    ->update(['riferimento_id' => $tenuta->id]);

                $this->unisciServizi($tenuta, $tolta);

                $quotaId = $tenuta->quota_id ?? $tolta->quota_id;
                $tolta->delete();
                $tenuta->forceFill([
                    'socio_id' => $principale->id,
                    'quota_id' => $quotaId,
                    'attivata_at' => $tenuta->attivata_at ?? $tolta->attivata_at,
                ])->save();

                // Con i corsi spenti il posto resta libero: la
                // promozione addebiterebbe piano e servizi mentre sono
                // chiusi (si promuove a mano quando si riattiva)
                if ($liberaPosto && Associazione::query()->find($corso->associazione_id)?->corsi() !== null) {
                    $this->promuoviPrimoInAttesa($corso, $operatore);
                }
            });
        }

        return $doppie->count();
    }

    /**
     * Servizi dell'iscrizione tolta in un'unione, secondo chi li ha già
     * addebitati (attivata_at: piano e servizi sono nati con la quota):
     * - tolta addebitata: tutti passano alla tenuta, che non addebita più
     *   nulla; quelli scelti su entrambe restano come istantanea storica
     *   senza servizio_id, con il prezzo pagato su quella quota;
     * - tolta mai addebitata e tenuta da addebitare: passano quelli che la
     *   tenuta non ha, e si addebitano quando si attiva;
     * - tolta mai addebitata e tenuta già addebitata: non passano, perché
     *   nessuno li addebiterebbe; restano scritti nelle note della tenuta.
     * Una tenuta mai addebitata eredita l'attivazione della tolta: i suoi
     * servizi non si addebiteranno più e anche questi finiscono nelle note.
     * Gli ID si leggono prima: MySQL non accetta una sottoquery sulla tabella
     * che sta aggiornando (errore 1093).
     */
    private function unisciServizi(IscrizioneCorso $tenuta, IscrizioneCorso $tolta): void
    {
        $nonAddebitati = function (iterable $servizi, string $quale) use ($tenuta): void {
            $elenco = collect($servizi)->map(fn (IscrizioneCorsoServizio $s): string => $s->nome.' (€ '.number_format((float) $s->prezzo, 2, ',', '.').($s->per_periodo ? ' a periodo' : '').')')->implode(', ');
            if ($elenco !== '') {
                $tenuta->note = trim(($tenuta->note ?? '')."\n".'Unione dei duplicati: servizi scelti '.$quale.', mai addebitati: '.$elenco.'.');
            }
        };

        if ($tenuta->attivata_at === null && $tolta->attivata_at !== null) {
            $nonAddebitati(IscrizioneCorsoServizio::query()->withoutGlobalScopes()->where('iscrizione_id', $tenuta->id)->orderBy('nome')->get(), 'in questa iscrizione');
        }

        $serviziTolta = IscrizioneCorsoServizio::query()->withoutGlobalScopes()->where('iscrizione_id', $tolta->id)->orderBy('nome')->get();
        if ($serviziTolta->isEmpty()) {
            return;
        }

        if ($tolta->attivata_at === null && $tenuta->attivata_at !== null) {
            $nonAddebitati($serviziTolta, 'nell\'altra iscrizione');

            return;
        }

        $giaTenuti = IscrizioneCorsoServizio::query()->withoutGlobalScopes()
            ->where('iscrizione_id', $tenuta->id)->whereNotNull('servizio_id')
            ->pluck('servizio_id')->all();
        IscrizioneCorsoServizio::query()->withoutGlobalScopes()
            ->where('iscrizione_id', $tolta->id)
            ->where(fn ($q) => $q->whereNull('servizio_id')->orWhereNotIn('servizio_id', $giaTenuti))
            ->update(['iscrizione_id' => $tenuta->id]);

        if ($tolta->attivata_at !== null) {
            IscrizioneCorsoServizio::query()->withoutGlobalScopes()
                ->where('iscrizione_id', $tolta->id)
                ->update(['iscrizione_id' => $tenuta->id, 'servizio_id' => null]);
        }
    }

    /**
     * Termine per pagare passato: se nessuna quota è stata pagata il posto
     * torna libero. Si tolgono le quote (e il carnet mai usato) e
     * l'iscrizione, così la persona può iscriversi di nuovo. Con una quota
     * pagata il termine si toglie; con un pagamento in corso si aspetta.
     */
    public function liberaNonPagata(IscrizioneCorso $iscrizione): bool
    {
        return DB::transaction(function () use ($iscrizione): bool {
            /** @var Corso $corso */
            $corso = Corso::query()->withoutGlobalScopes()->withTrashed()->whereKey($iscrizione->corso_id)->lockForUpdate()->firstOrFail();
            $bloccata = IscrizioneCorso::query()->withoutGlobalScopes()->whereKey($iscrizione->id)->lockForUpdate()->first();
            if ($bloccata === null || $bloccata->stato !== IscrizioneCorso::STATO_ATTIVA || $bloccata->paga_entro === null || $bloccata->paga_entro->isFuture()) {
                return false;
            }

            $carnet = $bloccata->quota_id === null ? null
                : Carnet::query()->withoutGlobalScopes()->where('quota_id', $bloccata->quota_id)->lockForUpdate()->first();
            $quote = Quota::ovunque()
                ->where(fn ($q) => $q->where(fn ($w) => $w->where('riferimento_type', $bloccata->getMorphClass())->where('riferimento_id', $bloccata->id))
                    ->when($bloccata->quota_id !== null, fn ($w) => $w->orWhere('id', $bloccata->quota_id)))
                ->lockForUpdate()->get();
            if ($quote->isEmpty() || $quote->contains(fn (Quota $q): bool => ! QuoteAttivitaSportive::nonPagata($q))
                || ($carnet !== null && $this->carnet->ingressiUsati($carnet) > 0)) {
                $bloccata->forceFill(['paga_entro' => null])->save();

                return false;
            }
            if ($quote->contains(fn (Quota $q): bool => QuoteAttivitaSportive::pagamentoInCorso($q))) {
                return false;
            }

            if ($carnet !== null) {
                $this->carnet->annulla($carnet);
                $carnet->forceFill(['quota_id' => null])->save();
            }
            foreach ($quote as $quota) {
                $quota->delete();
            }
            $this->avvisa($bloccata, $corso, IscrizioneCorsoNotification::ESITO_LIBERATO);
            $bloccata->delete();
            $this->promuoviPrimoInAttesa($corso, null);

            return true;
        });
    }

    /**
     * Email sull'esito di un'iscrizione fatta online, al socio o al tutore
     * del minorenne. Parte dopo il salvataggio; un invio non riuscito non
     * annulla l'iscrizione.
     */
    private function avvisa(IscrizioneCorso $iscrizione, Corso $corso, ?string $esito = null): void
    {
        if (! $iscrizione->online) {
            return;
        }
        if ($esito === null) {
            $this->preparaLink($iscrizione);
        }

        $socio = Socio::query()->withoutGlobalScopes()->find($iscrizione->socio_id);
        $indirizzo = trim((string) ($socio?->isMinorenne() && filled($socio->tutore_email) ? $socio->tutore_email : $socio?->email));
        if ($socio === null || $indirizzo === '') {
            return;
        }
        $notifica = new IscrizioneCorsoNotification($socio, $corso->nome, $esito ?? $iscrizione->stato,
            $esito === null ? $iscrizione->daPagareEntro()?->format('d/m/Y') : null);

        DB::afterCommit(function () use ($indirizzo, $notifica): void {
            rescue(fn () => Notification::route('mail', $indirizzo)->notify($notifica));
        });
    }

    /**
     * Link per pagare online la prima quota: vale almeno fino al termine,
     * anche quando il termine riparte o la quota si rifà. Vero se è nuovo.
     */
    private function preparaLink(IscrizioneCorso $iscrizione): bool
    {
        $iscrizione->load('quota');
        $quota = $iscrizione->quota;
        if (! $iscrizione->online || $iscrizione->stato !== IscrizioneCorso::STATO_ATTIVA || $quota === null || $quota->isPagata()) {
            return false;
        }
        $fino = $iscrizione->paga_entro ?? OraItaliana::giorno()->addDays(30)->endOfDay();
        if (blank($quota->payment_token)) {
            app(PaymentService::class)->generatePaymentToken($quota, max(1, (int) ceil(now()->diffInHours($fino))));

            return true;
        }
        if ($quota->payment_token_expires === null || $quota->payment_token_expires->lt($iscrizione->paga_entro ?? now())) {
            // Lo stesso link già mandato torna valido
            $quota->forceFill(['payment_token_expires' => $fino])->save();
        }

        return false;
    }

    private function termine(IscrizioneCorso $iscrizione, Corso $corso): ?CarbonInterface
    {
        return $iscrizione->online && $corso->iscrizioni_giorni_pagamento !== null
            ? OraItaliana::giorno()->addDays($corso->iscrizioni_giorni_pagamento)->endOfDay() : null;
    }

    /** Quote non pagate eliminate dall'ultimo ritiro fatto con cambiaStato. */
    public function quoteTolteAlRitiro(): int
    {
        return $this->quoteTolteAlRitiro;
    }

    /**
     * Cambia i periodi scelti di un'iscrizione a un centro estivo. I periodi
     * restano congelati al prezzo dell'iscrizione; quelli aggiunti prendono
     * il prezzo di listino. Se l'iscrizione occupa un posto, i periodi
     * aggiunti devono averne uno libero. Con una quota già pagata (anche in
     * parte) il cambio è ammesso solo se il totale resta lo stesso, e le
     * quote non si toccano; altrimenti le quote non pagate si rifanno con il
     * nuovo totale. I posti liberati vanno alla lista d'attesa. Restituisce
     * la prima iscrizione promossa.
     *
     * @param  iterable<PeriodoCorso|string>  $periodi
     */
    public function modificaPeriodi(IscrizioneCorso $iscrizione, iterable $periodi, ?Utente $operatore = null): ?IscrizioneCorso
    {
        return DB::transaction(function () use ($iscrizione, $periodi, $operatore): ?IscrizioneCorso {
            /** @var Corso $corso */
            $corso = Corso::query()->withoutGlobalScopes()->withTrashed()->whereKey($iscrizione->corso_id)->lockForUpdate()->firstOrFail();
            /** @var IscrizioneCorso $bloccata */
            $bloccata = IscrizioneCorso::query()->withoutGlobalScopes()->whereKey($iscrizione->id)->firstOrFail();

            if ($bloccata->stato === IscrizioneCorso::STATO_RITIRATA) {
                throw ValidationException::withMessages(['periodi' => 'L\'iscrizione è ritirata: i periodi non si cambiano.']);
            }
            if ($bloccata->piano_id !== null) {
                throw ValidationException::withMessages(['periodi' => 'L\'iscrizione ha un piano: i periodi valgono per le iscrizioni senza piano.']);
            }

            $nuovi = $this->periodiCentro->delCorso($corso, $periodi);
            if ($nuovi->isEmpty()) {
                throw ValidationException::withMessages(['periodi' => 'Scegli almeno un periodo del centro estivo.']);
            }

            $attuali = IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()->where('iscrizione_id', $bloccata->id)->get();
            $tenuti = $attuali->filter(fn (IscrizioneCorsoPeriodo $r): bool => $r->periodo_id !== null && $nuovi->contains('id', $r->periodo_id));
            $aggiunti = $nuovi->reject(fn (PeriodoCorso $p): bool => $tenuti->contains('periodo_id', $p->id))->values();
            $tolti = $attuali->reject(fn (IscrizioneCorsoPeriodo $r): bool => $tenuti->contains('id', $r->id));
            if ($aggiunti->isEmpty() && $tolti->isEmpty()) {
                return null;
            }

            $occupa = in_array($bloccata->stato, IscrizioneCorso::STATI_OCCUPANO_POSTO, true);
            if ($occupa) {
                $pieni = $this->periodiCentro->alCompleto($aggiunti, $bloccata->id);
                if ($pieni->isNotEmpty()) {
                    throw ValidationException::withMessages(['periodi' => PeriodiCentroEstivo::messaggioAlCompleto($pieni)]);
                }
            }

            $servizi = IscrizioneCorsoServizio::query()->withoutGlobalScopes()->where('iscrizione_id', $bloccata->id)->get();
            $totale = fn (float $periodi, int $quanti): int => (int) round(($periodi + (float) $servizi->sum(fn (IscrizioneCorsoServizio $s): float => $s->importo($quanti))) * 100);
            $prima = $totale((float) $attuali->sum(fn (IscrizioneCorsoPeriodo $r): float => (float) $r->prezzo), max(1, $attuali->count()));
            $dopo = $totale((float) $tenuti->sum(fn (IscrizioneCorsoPeriodo $r): float => (float) $r->prezzo)
                + (float) $aggiunti->sum(fn (PeriodoCorso $p): float => (float) $p->prezzo), $nuovi->count());

            $quote = Quota::ovunque()->conAnnullate()
                ->where('riferimento_type', $bloccata->getMorphClass())
                ->where('riferimento_id', $bloccata->id)
                ->lockForUpdate()
                ->get();
            // Rifare il totale rimetterebbe da pagare la quota che qualcuno ha annullato
            $annullata = $quote->contains(fn (Quota $q): bool => $q->isAnnullata());
            if ($annullata && $prima !== $dopo) {
                throw ValidationException::withMessages(['periodi' => 'L\'iscrizione ha una quota annullata: per cambiare il totale ripristinala prima da «Quote», oppure scegli periodi dello stesso prezzo.']);
            }
            // Pagata (anche in parte) o con un pagamento in corso: le
            // quote non si toccano
            $pagata = $quote->contains(fn (Quota $q): bool => ! QuoteAttivitaSportive::eliminabile($q));
            if ($pagata && $prima !== $dopo) {
                throw ValidationException::withMessages([
                    'periodi' => 'L\'iscrizione ha una quota pagata o con un pagamento in corso: si possono cambiare i periodi solo a parità di totale (€ '
                        .number_format($prima / 100, 2, ',', '.').', con i nuovi periodi € '.number_format($dopo / 100, 2, ',', '.').').',
                ]);
            }

            IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()->whereKey($tolti->modelKeys())->delete();
            $this->registraPeriodi($bloccata, $aggiunti);
            [$inizio, $fine] = self::estremi($nuovi);
            $bloccata->forceFill([
                'data_inizio' => $inizio->toDateString(),
                'data_fine' => $fine->toDateString(),
                'periodi' => $nuovi->count(),
            ])->save();

            // Quote da rifare: solo se nulla è stato pagato e l'iscrizione è
            // già stata addebitata (in lista d'attesa si addebita alla promozione)
            if (! $pagata && ! $annullata && $bloccata->attivata_at !== null) {
                foreach ($quote as $quota) {
                    $quota->delete();
                }
                $bloccata->forceFill(['quota_id' => null])->save();
                $socio = Socio::query()->withoutGlobalScopes()->find($bloccata->socio_id);
                if ($socio !== null) {
                    $this->attivaPiano($bloccata, $corso, $socio, null, $nuovi->count(), (bool) $bloccata->genera_quota, $operatore);
                    $this->preparaLink($bloccata);
                }
            }
            $iscrizione->setRawAttributes($bloccata->fresh()?->getAttributes() ?? $bloccata->getAttributes(), true);

            return $occupa && $tolti->isNotEmpty() ? $this->promuoviPrimoInAttesa($corso, $operatore) : null;
        });
    }

    /**
     * Copia i periodi scelti sull'iscrizione, con nome, date e prezzo del momento.
     *
     * @param  Collection<int, PeriodoCorso>  $periodi
     */
    private function registraPeriodi(IscrizioneCorso $iscrizione, Collection $periodi): void
    {
        foreach ($periodi as $periodo) {
            IscrizioneCorsoPeriodo::query()->create([
                'associazione_id' => $iscrizione->associazione_id,
                'iscrizione_id' => $iscrizione->id,
                'periodo_id' => $periodo->id,
                'nome' => $periodo->nome,
                'data_inizio' => $periodo->data_inizio->toDateString(),
                'data_fine' => $periodo->data_fine->toDateString(),
                'prezzo' => $periodo->prezzo,
            ]);
        }
    }

    /**
     * Primo giorno e ultimo giorno dei periodi.
     *
     * @param  Collection<int, PeriodoCorso>  $periodi
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    private static function estremi(Collection $periodi): array
    {
        $inizi = $periodi->map(fn (PeriodoCorso $p): string => $p->data_inizio->toDateString());
        $fini = $periodi->map(fn (PeriodoCorso $p): string => $p->data_fine->toDateString());

        return [Carbon::parse((string) $inizi->min()), Carbon::parse((string) $fini->max())];
    }

    /**
     * Ritiro: si eliminano le quote (e le rate) non pagate, con scadenza da
     * oggi in poi, dei periodi non ancora cominciati (periodoIniziato);
     * restano quelle pagate, quelle già scadute e quelle di un periodo già
     * cominciato, che il socio deve. Il carnet di un piano carnet resta al
     * socio (si annulla a parte, con la sua quota). Le quote tolte si
     * annotano sull'iscrizione (quote_tolte_al_ritiro): una riattivazione le
     * addebita di nuovo (riaddebitaDopoRitiro). Se non resta nessuna quota
     * dell'iscrizione, la riattivazione la addebita da capo da quel giorno,
     * come una promozione dalla lista d'attesa. Gira sotto il lock del
     * corso preso da cambiaStato.
     */
    private function togliQuoteAlRitiro(IscrizioneCorso $iscrizione, Corso $corso): void
    {
        $tolte = $this->quote->eliminaNonPagateFuture($iscrizione, $this->periodoIniziato($iscrizione, $corso));
        $this->quoteTolteAlRitiro = $tolte->count();
        if ($tolte->isEmpty()) {
            return;
        }

        $rimaste = Quota::ovunque()
            ->where('riferimento_type', $iscrizione->getMorphClass())
            ->where('riferimento_id', $iscrizione->id)
            ->orderBy('data_scadenza')
            ->orderBy('created_at')
            ->pluck('id');
        $quotaId = $iscrizione->quota_id !== null && Quota::ovunque()->whereKey($iscrizione->quota_id)->exists()
            ? $iscrizione->quota_id
            : $rimaste->first();

        $carnet = $iscrizione->piano_id !== null
            && PianoAbbonamento::query()->withoutGlobalScopes()->withTrashed()->whereKey($iscrizione->piano_id)->value('tipo') === PianoAbbonamento::TIPO_CARNET;
        // Con una rata annullata non si riparte da capo: tornerebbe anche quella
        $daCapo = $quotaId === null && ! $carnet && ! Quota::ovunque()->conAnnullate()
            ->where('riferimento_type', $iscrizione->getMorphClass())
            ->where('riferimento_id', $iscrizione->id)
            ->exists();

        $annotate = $daCapo ? null : array_merge(
            $iscrizione->quote_tolte_al_ritiro ?? [],
            $tolte->map(fn (Quota $q): array => [
                'tipo' => (string) $q->tipo,
                'importo' => (string) $q->importo,
                'data_scadenza' => $q->data_scadenza->toDateString(),
            ])->all(),
        );

        $iscrizione->forceFill([
            'quota_id' => $quotaId,
            'attivata_at' => $daCapo ? null : $iscrizione->attivata_at,
            'quote_tolte_al_ritiro' => $annotate,
        ])->save();
    }

    /**
     * Il periodo pagato da una quota dell'iscrizione è già cominciato (oggi
     * compreso): la quota resta dovuta anche dopo un ritiro. Piani mensili
     * o trimestrali: il mese o trimestre in cui cade la scadenza. Rate: il
     * periodo di ogni rata parte dalla sua scadenza, ma con le date scelte a
     * mano non prima dell'inizio dell'iscrizione. Quota unica (stagione,
     * periodi di un centro estivo, solo servizi): l'inizio dell'iscrizione.
     *
     * @return callable(Quota): bool
     */
    private function periodoIniziato(IscrizioneCorso $iscrizione, Corso $corso): callable
    {
        $oggi = OraItaliana::giorno();
        $piano = $iscrizione->piano_id !== null
            ? PianoAbbonamento::query()->withoutGlobalScopes()->withTrashed()->find($iscrizione->piano_id)
            : null;

        if ($piano !== null && $piano->aCadenza() && $iscrizione->data_inizio !== null) {
            $inizi = array_map(fn (array $voce): Carbon => $voce['inizio'], $this->scadenzario($corso, $piano, $iscrizione->data_inizio));

            return function (Quota $quota) use ($inizi, $oggi): bool {
                $inizio = null;
                foreach ($inizi as $candidato) {
                    if ($candidato->lte($quota->data_scadenza)) {
                        $inizio = $candidato;
                    }
                }

                return $inizio === null || $inizio->lte($oggi);
            };
        }

        if ($piano !== null && ! $piano->isCarnet() && $piano->numeroRate() > 1) {
            // Una data scelta può cadere prima dell'inizio (un acconto): chi si
            // ritira prima di cominciare non la deve
            $cominciata = $piano->rateScelte() === [] || $iscrizione->data_inizio === null || $iscrizione->data_inizio->lte($oggi);

            return fn (Quota $quota): bool => $cominciata && $quota->data_scadenza->lte($oggi);
        }

        $inizio = $iscrizione->data_inizio;

        return fn (Quota $quota): bool => $inizio === null || $inizio->lte($oggi);
    }

    /**
     * Riattivazione dopo un ritiro che ha tolto delle quote: si addebita di
     * nuovo quello che manca, una volta sola. Piani mensili o trimestrali:
     * i mesi (o trimestri) da oggi in poi che non hanno una quota. Rate e
     * quota unica: le quote tolte, con lo stesso importo e la scadenza di
     * allora (oggi, se è passata).
     */
    private function riaddebitaDopoRitiro(IscrizioneCorso $iscrizione, Corso $corso): void
    {
        /** @var list<array{tipo: string, importo: string, data_scadenza: string}>|null $tolte */
        $tolte = $iscrizione->quote_tolte_al_ritiro;
        if ($tolte === null) {
            return;
        }
        $iscrizione->forceFill(['quote_tolte_al_ritiro' => null])->save();

        $socio = Socio::query()->withoutGlobalScopes()->find($iscrizione->socio_id);
        if ($socio === null || ! $iscrizione->genera_quota) {
            return;
        }
        $piano = $iscrizione->piano_id !== null
            ? PianoAbbonamento::query()->withoutGlobalScopes()->withTrashed()->find($iscrizione->piano_id)
            : null;

        if ($piano !== null && $piano->aCadenza()) {
            // Anche le annullate: una rata annullata non si genera di nuovo
            $scadenze = Quota::ovunque()->conAnnullate()
                ->where('riferimento_type', $iscrizione->getMorphClass())
                ->where('riferimento_id', $iscrizione->id)
                ->pluck('data_scadenza')
                ->map(fn ($data): Carbon => Carbon::parse($data)->startOfDay());
            $tutte = $this->scadenzario($corso, $piano, $iscrizione->data_inizio ?? OraItaliana::giorno());
            $mancanti = [];
            foreach ($this->scadenzario($corso, $piano, $iscrizione->data_inizio ?? OraItaliana::giorno(), OraItaliana::giorno()) as $voce) {
                $prossima = collect($tutte)->first(fn (array $v): bool => $v['inizio']->gt($voce['inizio']));
                $coperta = $scadenze->contains(fn (Carbon $d): bool => $d->gte($voce['inizio']) && ($prossima === null || $d->lt($prossima['inizio'])));
                if (! $coperta) {
                    $mancanti[] = $voce;
                }
            }
            if ($mancanti !== []) {
                [$descrizione, $servizi] = $this->descrizioneQuota($iscrizione, $corso, $piano);
                $this->addebitaACadenza($iscrizione, $corso, $socio, $piano, $servizi, $descrizione, $mancanti);
            }

            return;
        }

        $prima = null;
        foreach ($tolte as $voce) {
            $scadenza = Carbon::parse($voce['data_scadenza'])->startOfDay();
            $quota = $this->quote->crea(
                $socio,
                $corso->categoriaQuota(),
                (float) $voce['importo'],
                $voce['tipo'],
                $iscrizione,
                $corso->stagione,
                $scadenza->gte(OraItaliana::giorno()) && ($piano?->rateScelte() ?? []) !== [] ? $scadenza : $this->slitta($scadenza->lt(OraItaliana::giorno()) ? OraItaliana::giorno() : $scadenza, $socio),
                natura: $piano->natura ?? $corso->natura,
                // Rimette quote tolte: l'importo è già quello ridotto
                riduzioni: false,
            );
            $prima ??= $quota;
        }
        if ($prima !== null && $iscrizione->quota_id === null) {
            $iscrizione->forceFill(['quota_id' => $prima->id])->save();
        }
    }

    /** Il corso ha esaurito i posti (capienza vuota = illimitata)? */
    public function postiEsauriti(Corso $corso): bool
    {
        if ($corso->capienza === null || $corso->capienza <= 0) {
            return false;
        }

        return $this->postiOccupati($corso) >= $corso->capienza;
    }

    public function postiOccupati(Corso $corso): int
    {
        return IscrizioneCorso::query()->withoutGlobalScopes()
            ->where('corso_id', $corso->id)
            ->occupanoPosto()
            ->count();
    }

    /**
     * Chi aspetta un posto, in ordine di arrivo. Chi nel frattempo non è stato
     * ammesso resta in lista e si salta: non gli si può chiedere una quota, e
     * non deve fermare il ritiro di un altro.
     *
     * @return Builder<IscrizioneCorso>
     */
    private function listaAttesa(Corso $corso): Builder
    {
        return IscrizioneCorso::query()->withoutGlobalScopes()
            ->where('corso_id', $corso->id)
            ->where('stato', IscrizioneCorso::STATO_LISTA_ATTESA)
            ->whereNotIn('socio_id', Socio::query()->withoutGlobalScopes()->where('associazione_id', $corso->associazione_id)->where('stato', Socio::STATO_NON_AMMESSO)->select('id'))
            ->orderBy('created_at')
            ->orderBy('id');
    }

    private function promuoviPrimoInAttesa(Corso $corso, ?Utente $operatore): ?IscrizioneCorso
    {
        if ($this->periodiCentro->haPeriodi($corso)) {
            return $this->promuoviPerPeriodi($corso, $operatore);
        }

        if ($this->postiEsauriti($corso) || $corso->data_fine?->lt(OraItaliana::giorno())) {
            return null;
        }

        /** @var IscrizioneCorso|null $prima */
        $prima = $this->listaAttesa($corso)->first();

        if ($prima === null) {
            return null;
        }

        $prima->forceFill(['stato' => IscrizioneCorso::STATO_ATTIVA])->save();
        if ($prima->attivata_at === null) {
            $this->attivaDaListaAttesa($prima, $corso, $operatore);
        }
        $this->avvisa($prima, $corso);

        return $prima;
    }

    /**
     * Centro estivo a periodi: i posti liberati possono bastare a più
     * iscrizioni in attesa (in settimane diverse). Si promuovono, in ordine
     * di arrivo, tutte quelle i cui periodi hanno ancora un posto;
     * restituisce la prima promossa. Chi aspettava un periodo già finito non
     * si promuove da solo: pagherebbe giorni che non può più usare.
     */
    private function promuoviPerPeriodi(Corso $corso, ?Utente $operatore): ?IscrizioneCorso
    {
        $inAttesa = $this->listaAttesa($corso)->get();

        $prima = null;
        foreach ($inAttesa as $candidata) {
            $scelti = $this->periodiCentro->attualiDi($candidata);
            $haPosto = $this->periodiCentro->conPeriodi($candidata)
                ? $scelti->every(fn (PeriodoCorso $p): bool => $p->data_fine->gte(OraItaliana::giorno())) && $this->periodiCentro->alCompleto($scelti)->isEmpty()
                : ! $this->postiEsauriti($corso);
            if (! $haPosto) {
                continue;
            }

            $candidata->forceFill(['stato' => IscrizioneCorso::STATO_ATTIVA])->save();
            if ($candidata->attivata_at === null) {
                $this->attivaDaListaAttesa($candidata, $corso, $operatore);
            }
            $this->avvisa($candidata, $corso);
            $prima ??= $candidata;
        }

        return $prima;
    }

    /**
     * C'è posto per l'iscrizione che passa a uno stato che lo occupa? Per
     * periodi (esclusa lei stessa) se ne ha, altrimenti sulla capienza del
     * corso.
     */
    private function controllaPosto(Corso $corso, IscrizioneCorso $iscrizione): void
    {
        if ($this->periodiCentro->conPeriodi($iscrizione)) {
            $pieni = $this->periodiCentro->alCompleto($this->periodiCentro->attualiDi($iscrizione), $iscrizione->id);
            if ($pieni->isNotEmpty()) {
                throw ValidationException::withMessages(['stato' => PeriodiCentroEstivo::messaggioAlCompleto($pieni).' L\'iscrizione resta in lista d\'attesa.']);
            }

            return;
        }

        if ($this->postiEsauriti($corso)) {
            throw ValidationException::withMessages(['stato' => 'Il corso è al completo: l\'iscrizione resta in lista d\'attesa.']);
        }
    }

    private function attivaDaListaAttesa(IscrizioneCorso $iscrizione, Corso $corso, ?Utente $operatore): void
    {
        $socio = Socio::query()->withoutGlobalScopes()->find($iscrizione->socio_id);
        if ($this->periodiCentro->conPeriodi($iscrizione)) {
            // Periodi datati: date e prezzi restano quelli scelti
            if ($socio !== null) {
                $this->attivaPiano($iscrizione, $corso, $socio, null, max(1, (int) $iscrizione->periodi), (bool) $iscrizione->genera_quota, $operatore);
            }

            return;
        }

        $piano = $iscrizione->piano_id !== null
            ? PianoAbbonamento::query()->withoutGlobalScopes()->find($iscrizione->piano_id)
            : null;

        // La copertura parte dalla promozione (o dall'inizio del corso, se è
        // più avanti), non dal giorno in cui si è entrati in lista d'attesa,
        // e vale per i periodi chiesti all'iscrizione: quelli che si pagano
        $periodi = max(1, (int) $iscrizione->periodi);
        $inizio = $iscrizione->data_inizio !== null && $iscrizione->data_inizio->gt(OraItaliana::giorno())
            ? $iscrizione->data_inizio
            : OraItaliana::giorno();
        if ($piano !== null && $piano->aCadenza()) {
            // Le quote partono dal mese (o trimestre) della promozione
            $periodi = max(1, count($this->scadenzario($corso, $piano, $inizio)));
        }
        $iscrizione->forceFill([
            'data_inizio' => $inizio->toDateString(),
            'data_fine' => $this->fineCopertura($corso, $piano, $inizio, $periodi)?->toDateString(),
            'periodi' => $periodi,
        ])->save();

        if ($socio !== null) {
            $this->attivaPiano($iscrizione, $corso, $socio, $piano, $periodi, (bool) $iscrizione->genera_quota, $operatore);
        }
    }

    /**
     * Quota del piano a periodo (prezzo × periodi, più i servizi scelti),
     * divisa nelle rate del piano (uguali, o con importi e date scelti a
     * mano), o carnet del piano carnet (con una quota
     * a parte per i servizi), collegati all'iscrizione. Senza piano i
     * servizi scelti fanno comunque una quota.
     */
    private function attivaPiano(IscrizioneCorso $iscrizione, Corso $corso, Socio $socio, ?PianoAbbonamento $piano, int $periodi, bool $generaQuota, ?Utente $operatore): void
    {
        // Segnata prima di generare: una riattivazione successiva (anche
        // senza piano o senza quota) non genera nulla
        $iscrizione->forceFill([
            'attivata_at' => now(),
            // Iscrizione online con un termine per pagare: vale dal giorno in cui prende il posto
            'paga_entro' => $this->termine($iscrizione, $corso),
        ])->save();

        $periodi = max(1, $periodi);
        $servizi = IscrizioneCorsoServizio::query()->withoutGlobalScopes()
            ->where('iscrizione_id', $iscrizione->id)
            ->orderBy('nome')
            ->get();
        $importoServizi = round((float) $servizi->sum(fn (IscrizioneCorsoServizio $s): float => $s->importo($periodi)), 2);
        $nomiServizi = $servizi->pluck('nome')->implode(', ');
        $etichettaCorso = $corso->etichettaTipo().' '.$corso->nome;

        if ($piano !== null && $piano->isCarnet()) {
            $carnet = $this->carnet->acquista($socio, $piano, generaQuota: $generaQuota, operatore: $operatore);
            if ($carnet->corso_id === null) {
                // Piano carnet generico scelto per questo corso: vale per il corso
                $carnet->forceFill(['corso_id' => $corso->id])->save();
            }
            if ($carnet->quota_id !== null) {
                $iscrizione->forceFill(['quota_id' => $carnet->quota_id])->save();
            }

            if ($generaQuota && $importoServizi > 0) {
                $quota = $this->quote->crea($socio, $corso->categoriaQuota(), $importoServizi, $etichettaCorso.' · '.$nomiServizi,
                    $iscrizione, $corso->stagione, natura: $corso->natura);
                if ($iscrizione->quota_id === null) {
                    $iscrizione->forceFill(['quota_id' => $quota->id])->save();
                }
            }

            return;
        }

        // Periodi datati di un centro estivo, ai prezzi congelati all'iscrizione
        $periodiScelti = $this->periodiScelti($iscrizione);
        $importoPeriodi = round((float) $periodiScelti->sum(fn (IscrizioneCorsoPeriodo $p): float => (float) $p->prezzo), 2);
        [$descrizione] = $this->descrizioneQuota($iscrizione, $corso, $piano, $servizi, $periodiScelti);

        if ($piano !== null && $piano->aCadenza()) {
            if ($generaQuota) {
                $this->addebitaACadenza($iscrizione, $corso, $socio, $piano, $servizi, $descrizione);
            }

            return;
        }

        $importo = round(($piano !== null ? (float) $piano->prezzo * $periodi : 0) + $importoPeriodi + $importoServizi, 2);
        if (! $generaQuota || $importo <= 0) {
            return;
        }

        $rate = $piano?->numeroRate() ?? 1;
        $scelte = $piano?->rateScelte() ?? [];
        $scadenze = match (true) {
            $periodiScelti->isNotEmpty() => [$this->scadenzaPeriodi($periodiScelti->first()->data_inizio, $socio)],
            // La data scelta a mano resta quella, anche in un giorno di chiusura
            $scelte !== [] => array_map(fn (array $r): Carbon => $r['scadenza']->lt(OraItaliana::giorno()) ? $this->slitta(OraItaliana::giorno(), $socio) : $r['scadenza'], $scelte),
            default => $this->scadenzeRate($rate, $piano?->mesiTraRate() ?? 1, $iscrizione->data_inizio, $socio),
        };
        $importi = self::dividiInRate($importo, $rate);
        if ($scelte !== []) {
            // Gli importi scelti, per i periodi dell'iscrizione; i servizi si pagano con la prima rata
            $importi = array_map(fn (array $r): float => round($r['importo'] * $periodi, 2), $scelte);
            $importi[0] = round($importi[0] + $importoServizi, 2);
        }

        $prima = null;
        foreach ($importi as $indice => $importoRata) {
            $quota = $this->quote->crea(
                $socio,
                $corso->categoriaQuota(),
                $importoRata,
                $rate > 1 ? self::conSuffisso($descrizione, ' · rata '.($indice + 1).'/'.$rate) : $descrizione,
                $iscrizione,
                $corso->stagione,
                $scadenze[$indice],
                natura: $piano->natura ?? $corso->natura,
            );
            $prima ??= $quota;
        }

        if ($prima !== null) {
            $iscrizione->forceFill(['quota_id' => $prima->id])->save();
        }
    }

    /** @return Collection<int, IscrizioneCorsoPeriodo> */
    private function periodiScelti(IscrizioneCorso $iscrizione): Collection
    {
        return IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()
            ->where('iscrizione_id', $iscrizione->id)
            ->orderBy('data_inizio')
            ->get();
    }

    /**
     * Descrizione della quota di un'iscrizione: "<Tipo> <nome> · piano ·
     * periodi + servizi", con i servizi scelti.
     *
     * @param  Collection<int, IscrizioneCorsoServizio>|null  $servizi
     * @param  Collection<int, IscrizioneCorsoPeriodo>|null  $periodiScelti
     * @return array{0: string, 1: Collection<int, IscrizioneCorsoServizio>}
     */
    private function descrizioneQuota(IscrizioneCorso $iscrizione, Corso $corso, ?PianoAbbonamento $piano, ?Collection $servizi = null, ?Collection $periodiScelti = null): array
    {
        $servizi ??= IscrizioneCorsoServizio::query()->withoutGlobalScopes()
            ->where('iscrizione_id', $iscrizione->id)
            ->orderBy('nome')
            ->get();
        $nomiServizi = $servizi->pluck('nome')->implode(', ');
        $nomiPeriodi = ($periodiScelti ?? $this->periodiScelti($iscrizione))->pluck('nome')->implode(', ');

        $descrizione = $corso->etichettaTipo().' '.$corso->nome
            .($piano !== null ? ' · '.$piano->nome : '')
            .($nomiPeriodi !== '' ? ' · '.$nomiPeriodi : '')
            .($nomiServizi !== '' ? ($piano !== null || $nomiPeriodi !== '' ? ' + ' : ' · ').$nomiServizi : '');

        return [$descrizione, $servizi];
    }

    /**
     * Importi delle rate in centesimi esatti: le prime uguali, l'ultima con
     * il resto (100 € in 3 rate: 33,33 + 33,33 + 33,34).
     *
     * @return list<float>
     */
    public static function dividiInRate(float $importo, int $rate): array
    {
        $rate = max(1, $rate);
        $centesimi = (int) round($importo * 100);
        $base = intdiv($centesimi, $rate);
        $importi = array_fill(0, $rate, $base);
        $importi[$rate - 1] += $centesimi - $base * $rate;

        return array_map(fn (int $c): float => $c / 100, $importi);
    }

    /**
     * Scadenze. Quota unica: tra i giorni concessi per il pagamento. Rate:
     * allineate al calendario dell'iscrizione, la prima al suo inizio (o
     * oggi, se è già cominciata) e le altre ogni $ogniMesi mesi, sempre dopo
     * la precedente. Un giorno di chiusura slitta al primo giorno aperto.
     *
     * @return list<CarbonInterface>
     */
    private function scadenzeRate(int $rate, int $ogniMesi, ?CarbonInterface $inizio, Socio $socio): array
    {
        if ($rate <= 1) {
            return [$this->slitta(OraItaliana::giorno()->addDays(QuoteAttivitaSportive::GIORNI_PAGAMENTO), $socio)];
        }

        $base = $inizio !== null && $inizio->gt(OraItaliana::giorno()) ? Carbon::instance($inizio)->startOfDay() : OraItaliana::giorno();
        $scadenze = [];

        for ($i = 0; $i < $rate; $i++) {
            $prossima = $this->slitta($base->copy()->addMonthsNoOverflow($i * $ogniMesi), $socio);
            if ($i > 0 && $prossima->lte($scadenze[$i - 1])) {
                $prossima = $this->slitta($scadenze[$i - 1]->copy()->addDay(), $socio);
            }
            $scadenze[] = $prossima;
        }

        return $scadenze;
    }

    /**
     * Scadenza della quota di un centro estivo a periodi: tra i giorni
     * concessi per il pagamento, ma non dopo l'inizio del primo periodo (e
     * non prima di oggi).
     */
    private function scadenzaPeriodi(CarbonInterface $primoGiorno, Socio $socio): Carbon
    {
        $scadenza = OraItaliana::giorno()->addDays(QuoteAttivitaSportive::GIORNI_PAGAMENTO);
        if ($primoGiorno->lt($scadenza)) {
            $scadenza = $primoGiorno->lt(OraItaliana::giorno()) ? OraItaliana::giorno() : Carbon::instance($primoGiorno)->startOfDay();
        }

        return $this->slitta($scadenza, $socio);
    }

    /**
     * Mesi (o trimestri) del corso per un piano a cadenza, a partire dal
     * periodo in cui comincia l'iscrizione ($inizio) fino alla fine del
     * corso: chi si iscrive tardi non paga i periodi già finiti. I trimestri
     * sono blocchi di tre mesi dal mese di inizio dell'iscrizione (dal mese
     * di inizio del corso per chi si iscrive in tempo); l'ultimo, se più
     * corto, costa in proporzione (prezzo × mesi / 3, al centesimo: la
     * frazione è in 'quota'). Con $daGiorno si tengono solo i periodi che
     * finiscono da quel giorno in poi (la riattivazione dopo un ritiro).
     * Ogni quota scade all'inizio del suo periodo, ma non prima di oggi;
     * vuoto se il corso non ha le date o è già finito.
     *
     * @return list<array{descrizione: string, inizio: Carbon, fine: Carbon, scadenza: Carbon, mesi: int, quota: float}>
     */
    public function scadenzario(Corso $corso, PianoAbbonamento $piano, CarbonInterface $inizio, ?CarbonInterface $daGiorno = null): array
    {
        if ($corso->data_inizio === null || $corso->data_fine === null) {
            return [];
        }

        $mesi = $piano->mesiCadenza();
        $inizioCorso = Carbon::instance($corso->data_inizio)->startOfDay();
        $fineCorso = Carbon::instance($corso->data_fine)->startOfDay();
        $ancora = Carbon::instance($inizio)->startOfDay();
        if ($ancora->lt($inizioCorso)) {
            $ancora = $inizioCorso->copy();
        }
        $daGiorno = $daGiorno !== null ? Carbon::instance($daGiorno)->startOfDay() : $ancora;
        $voci = [];

        for ($cursore = $ancora->copy()->startOfMonth(), $numero = 1; $cursore->lte($fineCorso); $cursore->addMonthsNoOverflow($mesi), $numero++) {
            $da = $cursore->lt($inizioCorso) ? $inizioCorso->copy() : $cursore->copy();
            $a = $cursore->copy()->addMonthsNoOverflow($mesi)->subDay();
            if ($a->gt($fineCorso)) {
                $a = $fineCorso->copy();
            }
            if ($a->lt($daGiorno)) {
                continue;
            }
            $mesiVoce = ($a->year - $cursore->year) * 12 + $a->month - $cursore->month + 1;

            $voci[] = [
                'descrizione' => $mesi === 1 ? self::mese($da, true) : "{$numero}° trimestre, ".self::intervalloMesi($da, $a),
                'inizio' => $da,
                'fine' => $a,
                'scadenza' => $da->lt(OraItaliana::giorno()) ? OraItaliana::giorno() : $da->copy(),
                'mesi' => $mesiVoce,
                'quota' => min(1, $mesiVoce / $mesi),
            ];
        }

        return $voci;
    }

    /**
     * @return non-empty-list<array{descrizione: string, inizio: Carbon, fine: Carbon, scadenza: Carbon, mesi: int, quota: float}>
     */
    private function scadenzarioOppureErrore(Corso $corso, PianoAbbonamento $piano, CarbonInterface $inizio): array
    {
        if ($corso->data_inizio === null || $corso->data_fine === null) {
            throw ValidationException::withMessages([
                'piano_id' => 'Il piano «'.$piano->nome.'» ha una quota '.($piano->mesiCadenza() === 1 ? 'al mese' : 'a trimestre').': indica le date di inizio e di fine del corso.',
            ]);
        }

        $voci = $this->scadenzario($corso, $piano, $inizio);
        if ($voci === []) {
            throw ValidationException::withMessages([
                'piano_id' => 'Il corso finisce il '.$corso->data_fine->format('d/m/Y').': con questo piano non resta nessun periodo da pagare.',
            ]);
        }

        return $voci;
    }

    /**
     * Una quota per ogni mese o trimestre dello scadenzario: il prezzo del
     * piano più i servizi a periodo (in proporzione per un ultimo trimestre
     * più corto); i servizi a prezzo fisso vanno sulla prima. La prima
     * quota è quella collegata all'iscrizione (quota_id). Con $voci (la
     * riattivazione dopo un ritiro) si addebitano solo quelle, senza i
     * servizi fissi già addebitati all'iscrizione.
     *
     * @param  Collection<int, IscrizioneCorsoServizio>  $servizi
     * @param  list<array{descrizione: string, inizio: Carbon, fine: Carbon, scadenza: Carbon, mesi: int, quota: float}>|null  $voci
     */
    private function addebitaACadenza(IscrizioneCorso $iscrizione, Corso $corso, Socio $socio, PianoAbbonamento $piano, Collection $servizi, string $descrizione, ?array $voci = null): void
    {
        $aPeriodo = (float) $servizi->filter(fn (IscrizioneCorsoServizio $s): bool => (bool) $s->per_periodo)->sum(fn (IscrizioneCorsoServizio $s): float => (float) $s->prezzo);
        $fissi = $voci === null
            ? (float) $servizi->reject(fn (IscrizioneCorsoServizio $s): bool => (bool) $s->per_periodo)->sum(fn (IscrizioneCorsoServizio $s): float => (float) $s->prezzo)
            : 0.0;

        $prima = null;
        foreach ($voci ?? $this->scadenzario($corso, $piano, $iscrizione->data_inizio ?? OraItaliana::giorno()) as $indice => $voce) {
            $importo = round(((float) $piano->prezzo + $aPeriodo) * $voce['quota'] + ($indice === 0 ? $fissi : 0), 2);
            if ($importo <= 0) {
                continue;
            }

            $quota = $this->quote->crea(
                $socio,
                $corso->categoriaQuota(),
                $importo,
                self::conSuffisso($descrizione, ' · '.$voce['descrizione']),
                $iscrizione,
                $corso->stagione,
                $this->slitta($voce['scadenza'], $socio),
                natura: $piano->natura ?? $corso->natura,
            );
            $prima ??= $quota;
        }

        if ($prima !== null && ($voci === null || $iscrizione->quota_id === null)) {
            $iscrizione->forceFill(['quota_id' => $prima->id])->save();
        }
    }

    /**
     * Ultimo giorno coperto dall'iscrizione: la fine del corso per i piani
     * a cadenza, i carnet e senza piano; altrimenti la durata del piano.
     */
    private function fineCopertura(Corso $corso, ?PianoAbbonamento $piano, CarbonInterface $inizio, int $periodi): ?CarbonInterface
    {
        if ($piano === null || $piano->isCarnet() || $piano->aCadenza()) {
            return $corso->data_fine;
        }

        return $piano->fineDa($inizio, $periodi);
    }

    /** Scadenza calcolata spostata dal giorno di chiusura della sede del socio al primo giorno aperto. */
    private function slitta(CarbonInterface $data, Socio $socio): Carbon
    {
        return $this->calendario->slittaSeChiuso($data, $socio->sede_id, $socio->associazione_id)->startOfDay();
    }

    private static function mese(CarbonInterface $data, bool $conAnno): string
    {
        return Carbon::instance($data)->locale('it')->translatedFormat($conAnno ? 'F Y' : 'F');
    }

    /** "ottobre–dicembre 2026", "novembre 2026–gennaio 2027", "giugno 2027". */
    private static function intervalloMesi(CarbonInterface $da, CarbonInterface $a): string
    {
        if ($da->format('Y-m') === $a->format('Y-m')) {
            return self::mese($da, true);
        }

        return self::mese($da, $da->year !== $a->year).'–'.self::mese($a, true);
    }

    /** Descrizione tagliata ai 100 caratteri della quota senza perdere il suffisso della rata. */
    private static function conSuffisso(string $descrizione, string $suffisso): string
    {
        return mb_substr($descrizione, 0, 100 - mb_strlen($suffisso)).$suffisso;
    }

    /**
     * L'importo da addebitare deve stare in una quota (decimal 10,2): si
     * controlla all'iscrizione, non quando un posto si libera e la promozione
     * dalla lista d'attesa farebbe fallire il ritiro di un altro socio.
     *
     * @param  Collection<int, ServizioCorso>  $servizi
     */
    private function controllaImporto(?PianoAbbonamento $piano, int $periodi, Collection $servizi, float $importoPeriodi = 0): void
    {
        $periodi = max(1, $periodi);
        $importo = ($piano !== null && ! $piano->isCarnet() ? (float) $piano->prezzo * $periodi : 0) + $importoPeriodi
            + (float) $servizi->sum(fn (ServizioCorso $s): float => (float) $s->prezzo * ($s->per_periodo ? $periodi : 1));

        if (round($importo, 2) > self::IMPORTO_MASSIMO) {
            throw ValidationException::withMessages([
                'servizi' => 'L\'importo dell\'iscrizione supera quello massimo di una quota (99.999.999,99 €): riduci i periodi o i servizi.',
            ]);
        }
    }

    /**
     * Servizi scelti: solo quelli attivi del corso (un id di un altro corso
     * o di un'altra associazione è rifiutato).
     *
     * @param  iterable<ServizioCorso|string>  $servizi
     * @return Collection<int, ServizioCorso>
     */
    private function serviziDelCorso(Corso $corso, iterable $servizi): Collection
    {
        $ids = collect($servizi)->map(fn ($s) => $s instanceof ServizioCorso ? $s->id : (string) $s)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $trovati = ServizioCorso::query()->withoutGlobalScopes()
            ->where('corso_id', $corso->id)
            ->where('associazione_id', $corso->associazione_id)
            ->where('attivo', true)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->sharedLock()
            ->get();

        if ($trovati->count() !== $ids->count()) {
            throw ValidationException::withMessages(['servizi' => 'Uno dei servizi scelti non è del corso o non è più disponibile.']);
        }

        return $trovati;
    }
}
