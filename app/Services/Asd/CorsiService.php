<?php

namespace App\Services\Asd;

use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\EventiVita\SerieEventiService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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
 */
class CorsiService
{
    public function __construct(
        private readonly SerieEventiService $serie,
        private readonly CarnetService $carnet,
        private readonly QuoteAttivitaSportive $quote,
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
            throw ValidationException::withMessages(['istruttore_id' => 'L\'istruttore scelto non è assegnato al corso.']);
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
    ): IscrizioneCorso {
        if ($socio->associazione_id !== $corso->associazione_id) {
            throw ValidationException::withMessages(['socio_id' => 'Socio non trovato.']);
        }
        if ($piano !== null && $piano->corso_id !== null && $piano->corso_id !== $corso->id) {
            throw ValidationException::withMessages(['piano_id' => 'Il piano scelto è di un altro corso.']);
        }
        if ($corso->stato === Corso::STATO_ARCHIVIATO) {
            throw ValidationException::withMessages(['socio_id' => 'Il corso è archiviato: non accetta iscrizioni.']);
        }

        $dataInizio ??= $corso->data_inizio !== null && $corso->data_inizio->gt(today()) ? $corso->data_inizio : today();

        try {
            return DB::transaction(function () use ($corso, $socio, $piano, $dataInizio, $periodi, $generaQuota, $note, $operatore): IscrizioneCorso {
                // Lock sulla riga del corso: le iscrizioni concorrenti si
                // mettono in fila e il conteggio dei posti è quello vero;
                // capienza e stato si leggono dalla riga bloccata
                $corso = Corso::query()->withoutGlobalScopes()->whereKey($corso->id)->lockForUpdate()->first()
                    ?? throw ValidationException::withMessages(['socio_id' => 'Corso non trovato.']);
                if ($corso->stato === Corso::STATO_ARCHIVIATO) {
                    throw ValidationException::withMessages(['socio_id' => 'Il corso è archiviato: non accetta iscrizioni.']);
                }

                $esistente = IscrizioneCorso::query()->withoutGlobalScopes()
                    ->where('corso_id', $corso->id)
                    ->where('socio_id', $socio->id)
                    ->first();
                if ($esistente !== null) {
                    throw ValidationException::withMessages([
                        'socio_id' => $socio->nome_completo.' è già iscritto al corso ('.mb_strtolower($esistente->etichettaStato()).').',
                    ]);
                }

                $inAttesa = $this->postiEsauriti($corso);

                $iscrizione = IscrizioneCorso::query()->create([
                    'associazione_id' => $corso->associazione_id,
                    'corso_id' => $corso->id,
                    'socio_id' => $socio->id,
                    'piano_id' => $piano?->id,
                    'stato' => $inAttesa ? IscrizioneCorso::STATO_LISTA_ATTESA : IscrizioneCorso::STATO_ATTIVA,
                    'data_iscrizione' => today()->toDateString(),
                    'data_inizio' => $dataInizio->toDateString(),
                    'data_fine' => ($piano !== null && ! $piano->isCarnet()
                        ? $piano->fineDa($dataInizio, $periodi)
                        : $corso->data_fine)?->toDateString(),
                    'periodi' => max(1, $periodi),
                    'genera_quota' => $generaQuota,
                    'note' => $note,
                ]);

                if (! $inAttesa) {
                    $this->attivaPiano($iscrizione, $corso, $socio, $piano, $periodi, $generaQuota, $operatore);
                }

                return $iscrizione;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['socio_id' => $socio->nome_completo.' è già iscritto al corso.']);
        }
    }

    /**
     * Cambio di stato dell'iscrizione. Un ritiro libera il posto e promuove
     * il primo in lista d'attesa (la sospensione tiene il posto); il
     * passaggio manuale da lista d'attesa ad attiva rispetta la capienza.
     * Restituisce l'iscrizione promossa, se c'è.
     */
    public function cambiaStato(IscrizioneCorso $iscrizione, string $stato, ?Utente $operatore = null): ?IscrizioneCorso
    {
        if (! array_key_exists($stato, IscrizioneCorso::STATI)) {
            throw ValidationException::withMessages(['stato' => 'Stato non valido.']);
        }

        return DB::transaction(function () use ($iscrizione, $stato, $operatore): ?IscrizioneCorso {
            /** @var Corso $corso */
            $corso = Corso::query()->withoutGlobalScopes()->withTrashed()->whereKey($iscrizione->corso_id)->lockForUpdate()->firstOrFail();
            /** @var IscrizioneCorso $bloccata */
            $bloccata = IscrizioneCorso::query()->withoutGlobalScopes()->whereKey($iscrizione->id)->firstOrFail();

            $precedente = $bloccata->stato;
            if ($precedente === $stato) {
                return null;
            }

            $occupava = in_array($precedente, IscrizioneCorso::STATI_OCCUPANO_POSTO, true);
            $occupera = in_array($stato, IscrizioneCorso::STATI_OCCUPANO_POSTO, true);
            if (! $occupava && $occupera && $this->postiEsauriti($corso)) {
                throw ValidationException::withMessages(['stato' => 'Il corso è al completo: l\'iscrizione resta in lista d\'attesa.']);
            }

            $bloccata->forceFill(['stato' => $stato])->save();

            // Primo posto dell'iscrizione (dalla lista d'attesa, anche dopo
            // un ritiro): nasce ora la quota (o il carnet). Una
            // riattivazione tiene quelli già generati
            if ($occupera && $bloccata->attivata_at === null) {
                $this->attivaDaListaAttesa($bloccata, $corso, $operatore);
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
     * Rifiutata se l'iscrizione ha una quota: la quota resterebbe senza
     * corso (fuori, per esempio, dalla base dei compensi degli istruttori).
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

            if ($bloccata->quota_id !== null && Quota::query()->withoutGlobalScopes()->whereKey($bloccata->quota_id)->exists()) {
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
                Quota::query()->withoutGlobalScopes()
                    ->where('riferimento_type', $tolta->getMorphClass())
                    ->where('riferimento_id', $tolta->id)
                    ->update(['riferimento_id' => $tenuta->id]);

                $quotaId = $tenuta->quota_id ?? $tolta->quota_id;
                $tolta->delete();
                $tenuta->forceFill([
                    'socio_id' => $principale->id,
                    'quota_id' => $quotaId,
                    'attivata_at' => $tenuta->attivata_at ?? $tolta->attivata_at,
                ])->save();

                if ($liberaPosto) {
                    $this->promuoviPrimoInAttesa($corso, $operatore);
                }
            });
        }

        return $doppie->count();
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

    private function promuoviPrimoInAttesa(Corso $corso, ?Utente $operatore): ?IscrizioneCorso
    {
        if ($this->postiEsauriti($corso)) {
            return null;
        }

        /** @var IscrizioneCorso|null $prima */
        $prima = IscrizioneCorso::query()->withoutGlobalScopes()
            ->where('corso_id', $corso->id)
            ->where('stato', IscrizioneCorso::STATO_LISTA_ATTESA)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($prima === null) {
            return null;
        }

        $prima->forceFill(['stato' => IscrizioneCorso::STATO_ATTIVA])->save();
        if ($prima->attivata_at === null) {
            $this->attivaDaListaAttesa($prima, $corso, $operatore);
        }

        return $prima;
    }

    private function attivaDaListaAttesa(IscrizioneCorso $iscrizione, Corso $corso, ?Utente $operatore): void
    {
        $socio = Socio::query()->withoutGlobalScopes()->find($iscrizione->socio_id);
        $piano = $iscrizione->piano_id !== null
            ? PianoAbbonamento::query()->withoutGlobalScopes()->find($iscrizione->piano_id)
            : null;

        // La copertura parte dalla promozione (o dall'inizio del corso, se è
        // più avanti), non dal giorno in cui si è entrati in lista d'attesa,
        // e vale per i periodi chiesti all'iscrizione: quelli che si pagano
        $periodi = max(1, (int) $iscrizione->periodi);
        $inizio = $iscrizione->data_inizio !== null && $iscrizione->data_inizio->gt(today())
            ? $iscrizione->data_inizio
            : today();
        $iscrizione->forceFill([
            'data_inizio' => $inizio->toDateString(),
            'data_fine' => ($piano !== null && ! $piano->isCarnet()
                ? $piano->fineDa($inizio, $periodi)
                : $corso->data_fine)?->toDateString(),
        ])->save();

        if ($socio !== null) {
            $this->attivaPiano($iscrizione, $corso, $socio, $piano, $periodi, (bool) $iscrizione->genera_quota, $operatore);
        }
    }

    /**
     * Quota del piano a periodo (prezzo × periodi) o carnet del piano
     * carnet, collegati all'iscrizione.
     */
    private function attivaPiano(IscrizioneCorso $iscrizione, Corso $corso, Socio $socio, ?PianoAbbonamento $piano, int $periodi, bool $generaQuota, ?Utente $operatore): void
    {
        // Segnata prima di generare: una riattivazione successiva (anche
        // senza piano o senza quota) non genera nulla
        $iscrizione->forceFill(['attivata_at' => now()])->save();

        if ($piano === null) {
            return;
        }

        if ($piano->isCarnet()) {
            $carnet = $this->carnet->acquista($socio, $piano, generaQuota: $generaQuota, operatore: $operatore);
            if ($carnet->corso_id === null) {
                // Piano carnet generico scelto per questo corso: vale per il corso
                $carnet->forceFill(['corso_id' => $corso->id])->save();
            }
            if ($carnet->quota_id !== null) {
                $iscrizione->forceFill(['quota_id' => $carnet->quota_id])->save();
            }

            return;
        }

        $importo = (float) $piano->prezzo * max(1, $periodi);
        if (! $generaQuota || $importo <= 0) {
            return;
        }

        $quota = $this->quote->crea(
            $socio,
            $corso->categoriaQuota(),
            $importo,
            $corso->etichettaTipo().' '.$corso->nome.' · '.$piano->nome,
            $iscrizione,
            $corso->stagione,
            natura: $piano->natura ?? $corso->natura,
        );
        $iscrizione->forceFill(['quota_id' => $quota->id])->save();
    }
}
