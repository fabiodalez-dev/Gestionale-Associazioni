<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\IscrizioneCorsoPeriodo;
use App\Models\PianoAbbonamento;
use App\Models\PresenzaSede;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Carnet di ingressi (modalità ASD/SSD, issue #83): acquisto, scalo al
 * check-in delle lezioni (o, se l'associazione lo sceglie, alle presenze in
 * sede), storno, rettifica, annullo e scadenze.
 *
 * Concorrenza: ogni modifica degli ingressi blocca prima tutti i carnet del
 * socio (SELECT … FOR UPDATE in ordine di id), poi legge i movimenti. Due
 * check-in dello stesso socio si mettono in fila sul lock, e il secondo
 * vede lo scalo del primo: uno scalo per lezione (o presenza), anche con la
 * stessa tessera letta due volte o lo stesso modulo inviato due volte. Il
 * check-in blocca i carnet come prima istruzione della sua transazione, così
 * le letture successive vedono i dati aggiornati (vedi bloccaCarnet).
 */
class CarnetService
{
    public function __construct(private readonly QuoteAttivitaSportive $quote) {}

    /**
     * Acquisto di un carnet dal piano (tipo carnet): ingressi e scadenza dal
     * piano, movimento di ricarica e, se il prezzo è positivo e richiesto,
     * la quota di categoria "carnet".
     */
    public function acquista(
        Socio $socio,
        PianoAbbonamento $piano,
        ?CarbonInterface $dataAcquisto = null,
        bool $generaQuota = true,
        ?Utente $operatore = null,
    ): Carnet {
        if (! $piano->isCarnet() || (int) $piano->ingressi < 1) {
            throw ValidationException::withMessages(['piano_id' => 'Il piano scelto non è un carnet di ingressi.']);
        }
        if ($socio->stato === Socio::STATO_NON_AMMESSO) {
            throw ValidationException::withMessages(['socio_id' => 'Questa persona non è stata ammessa: non le si può registrare un carnet.']);
        }

        $dataAcquisto ??= OraItaliana::giorno();

        $scadenza = $piano->validita_giorni !== null && $piano->validita_giorni > 0
            ? $dataAcquisto->copy()->addDays($piano->validita_giorni - 1)->startOfDay()
            : null;

        return DB::transaction(function () use ($socio, $piano, $dataAcquisto, $scadenza, $generaQuota, $operatore): Carnet {
            $carnet = Carnet::query()->create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'piano_id' => $piano->id,
                'corso_id' => $piano->corso_id,
                'nome' => $piano->nome,
                'ingressi_totali' => (int) $piano->ingressi,
                'ingressi_residui' => (int) $piano->ingressi,
                'data_acquisto' => $dataAcquisto->toDateString(),
                'data_scadenza' => $scadenza?->toDateString(),
                // Un acquisto retrodatato può essere già scaduto (vale fino a
                // oggi compreso)
                'stato' => $scadenza !== null && $scadenza->lt(OraItaliana::giorno()) ? Carnet::STATO_SCADUTO : Carnet::STATO_ATTIVO,
            ]);

            $this->movimento($carnet, CarnetMovimento::TIPO_RICARICA, (int) $piano->ingressi, $operatore, nota: 'Acquisto');

            if ($generaQuota && (float) $piano->prezzo > 0) {
                $quota = $this->quote->crea(
                    $socio,
                    Quota::CATEGORIA_CARNET,
                    (float) $piano->prezzo,
                    'Carnet '.$piano->nome,
                    $carnet,
                    // Il corso del piano anche se eliminato o di un'altra sede
                    natura: $piano->natura ?? ($piano->corso_id !== null ? Corso::withoutGlobalScopes()->withTrashed()->whereKey($piano->corso_id)->value('natura') : null),
                );
                $carnet->forceFill(['quota_id' => $quota->id])->save();
            }

            return $carnet;
        });
    }

    /**
     * Blocca tutti i carnet del socio (FOR UPDATE, in ordine di id) e li
     * restituisce. Da chiamare come prima istruzione della transazione: le
     * letture successive vedono gli scali dei check-in concorrenti.
     *
     * @return Collection<int, Carnet>
     */
    public function bloccaCarnet(Socio $socio): Collection
    {
        return Carnet::query()->withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Check-in a una lezione: scala un ingresso, una volta sola per
     * lezione. Non scala se il socio ha un'iscrizione attiva al corso con
     * un abbonamento a periodo (o senza piano) che copre il giorno della
     * lezione. Tra i carnet utilizzabili (del corso o generici) usa quello
     * che scade prima. Per una lezione passata conta chi valeva quel giorno.
     */
    public function scalaPerLezione(Socio $socio, Evento $evento, ?Utente $operatore = null): EsitoScalo
    {
        if ($evento->corso_id === null || $evento->isAnnullato() || $this->impostazioni($socio) === null) {
            return new EsitoScalo(EsitoScalo::NON_APPLICABILE);
        }

        return $this->conFreno($socio, 'e', (string) $evento->id, fn (): EsitoScalo => DB::transaction(function () use ($socio, $evento, $operatore): EsitoScalo {
            $esito = $this->valuta($this->bloccaCarnet($socio), $socio, $evento);
            if (! $esito->daScalare() || $esito->carnet === null) {
                return $esito;
            }

            $this->scala($esito->carnet, $operatore, eventoId: (string) $evento->id);

            return new EsitoScalo(EsitoScalo::SCALATO, $esito->carnet);
        }));
    }

    /** Che cosa farebbe scalaPerLezione(), senza scalare. */
    public function valutaLezione(Socio $socio, Evento $evento): EsitoScalo
    {
        return $evento->corso_id === null || $evento->isAnnullato() || $this->impostazioni($socio) === null
            ? new EsitoScalo(EsitoScalo::NON_APPLICABILE)
            : $this->valuta(Carnet::query()->withoutGlobalScopes()->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id)->get(), $socio, $evento);
    }

    /** La segreteria ha restituito l'ingresso usato per questa lezione. */
    public function restituito(Socio $socio, Evento $evento): bool
    {
        return CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_STORNO)->where('evento_id', $evento->id)
            ->whereIn('carnet_id', Carnet::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->select('id'))->exists();
    }

    /** @param  Collection<int, Carnet>  $carnet */
    private function valuta(Collection $carnet, Socio $socio, Evento $evento): EsitoScalo
    {
        $giaScalato = $this->giaScalato($carnet, 'evento_id', (string) $evento->id);
        if ($giaScalato !== null) {
            return new EsitoScalo(EsitoScalo::GIA_SCALATO, $giaScalato);
        }
        if ($this->copertoDaAbbonamento($socio, $evento)) {
            return new EsitoScalo(EsitoScalo::NON_NECESSARIO);
        }

        $giorno = $evento->data_evento->copy()->startOfDay()->min(OraItaliana::giorno());
        $scelto = $this->scegli($carnet, fn (Carnet $c) => $c->corso_id === null || $c->corso_id === $evento->corso_id, $giorno);

        return new EsitoScalo($scelto === null ? EsitoScalo::NESSUN_INGRESSO : EsitoScalo::DA_SCALARE, $scelto);
    }

    /**
     * Presenza in sede dal kiosk (solo se l'associazione ha attivato lo
     * scalo al kiosk): scala un ingresso da un carnet generico (senza
     * corso), una volta sola per presenza. Non blocca mai l'ingresso.
     */
    public function scalaPerPresenza(Socio $socio, PresenzaSede $presenza, ?Utente $operatore = null): EsitoScalo
    {
        $asd = $this->impostazioni($socio);
        if ($asd === null || ! $asd->carnet_scala_al_kiosk) {
            return new EsitoScalo(EsitoScalo::NON_APPLICABILE);
        }

        return $this->conFreno($socio, 'p', (string) $presenza->id, fn (): EsitoScalo => DB::transaction(function () use ($socio, $presenza, $operatore): EsitoScalo {
            $carnet = $this->bloccaCarnet($socio);

            $giaScalato = $this->giaScalato($carnet, 'presenza_sede_id', (string) $presenza->id);
            if ($giaScalato !== null) {
                return new EsitoScalo(EsitoScalo::GIA_SCALATO, $giaScalato);
            }

            $scelto = $this->scegli($carnet, fn (Carnet $c) => $c->corso_id === null);
            if ($scelto === null) {
                return new EsitoScalo(EsitoScalo::NESSUN_INGRESSO);
            }

            $this->scala($scelto, $operatore, presenzaId: (string) $presenza->id);

            return new EsitoScalo(EsitoScalo::SCALATO, $scelto);
        }));
    }

    /**
     * Rete di sicurezza del database (chiave_scalo unica): se uno scalo per
     * la stessa lezione o presenza del socio è già registrato senza che il
     * lock lo abbia fatto vedere, l'inserimento fallisce, la transazione
     * (o il savepoint, dentro quella del check-in) torna indietro con il
     * saldo del carnet, e l'esito è "già scalato" invece di un errore.
     *
     * @param  callable(): EsitoScalo  $scalo
     */
    private function conFreno(Socio $socio, string $ambito, string $id, callable $scalo): EsitoScalo
    {
        try {
            return $scalo();
        } catch (UniqueConstraintViolationException $e) {
            $esistente = CarnetMovimento::query()->withoutGlobalScopes()
                ->where('chiave_scalo', self::chiaveScalo((string) $socio->id, $ambito, $id))
                // Lettura con lock: in una transazione esterna già aperta
                // una lettura semplice guarderebbe la vecchia istantanea,
                // senza la riga dello scalo concorrente appena confermata
                ->lockForUpdate()
                ->first();
            if ($esistente === null) {
                throw $e;
            }

            return new EsitoScalo(EsitoScalo::GIA_SCALATO, Carnet::query()->withoutGlobalScopes()->find($esistente->carnet_id));
        }
    }

    /** Chiave unica di uno scalo: "socio:e:evento" o "socio:p:presenza". */
    public static function chiaveScalo(string $socioId, string $ambito, string $id): string
    {
        return $socioId.':'.$ambito.':'.$id;
    }

    /**
     * Storno di uno scalo (ingresso restituito): una volta sola, anche con
     * un doppio invio (storno_di_id è unico). Restituisce lo storno, nuovo o
     * già esistente.
     */
    public function storna(CarnetMovimento $scalo, ?Utente $operatore = null, ?string $nota = null): CarnetMovimento
    {
        if ($scalo->tipo !== CarnetMovimento::TIPO_SCALO) {
            throw ValidationException::withMessages(['movimento' => 'Si possono stornare solo gli ingressi.']);
        }

        try {
            return DB::transaction(function () use ($scalo, $operatore, $nota): CarnetMovimento {
                /** @var Carnet $carnet */
                $carnet = Carnet::query()->withoutGlobalScopes()->whereKey($scalo->carnet_id)->lockForUpdate()->firstOrFail();

                $esistente = CarnetMovimento::query()->withoutGlobalScopes()->where('storno_di_id', $scalo->id)->first();
                if ($esistente !== null) {
                    return $esistente;
                }

                if ($carnet->stato === Carnet::STATO_ANNULLATO) {
                    throw ValidationException::withMessages(['movimento' => 'Il carnet è annullato.']);
                }

                // Il saldo non supera gli ingressi totali: se è già pieno (per
                // esempio dopo una rettifica +1) lo storno non avrebbe dove
                // andare, e un movimento +1 non coprirebbe nulla nel saldo
                if ($carnet->ingressi_residui >= $carnet->ingressi_totali) {
                    throw ValidationException::withMessages([
                        'movimento' => 'Il carnet ha già tutti gli ingressi: non c\'è nulla da restituire.',
                    ]);
                }

                $carnet->ingressi_residui++;
                $carnet->stato = $this->statoCalcolato($carnet);
                $carnet->save();

                // Lo scalo stornato libera la chiave: la stessa lezione o
                // presenza si potrà scalare di nuovo
                CarnetMovimento::query()->withoutGlobalScopes()->whereKey($scalo->id)->update(['chiave_scalo' => null]);

                return $this->movimento($carnet, CarnetMovimento::TIPO_STORNO, 1, $operatore, [
                    'evento_id' => $scalo->evento_id,
                    'presenza_sede_id' => $scalo->presenza_sede_id,
                    'storno_di_id' => $scalo->id,
                ], $nota);
            });
        } catch (UniqueConstraintViolationException) {
            // Storno concorrente arrivato prima: vale il suo
            return CarnetMovimento::query()->withoutGlobalScopes()->where('storno_di_id', $scalo->id)->firstOrFail();
        }
    }

    /**
     * Restituisce gli ingressi già scalati per una lezione annullata.
     *
     * @return int ingressi restituiti
     */
    public function restituisciPerLezione(Evento $lezione, ?Utente $operatore = null): int
    {
        $restituiti = 0;
        $scali = CarnetMovimento::query()->withoutGlobalScopes()->where('associazione_id', $lezione->associazione_id)
            ->where('evento_id', $lezione->id)->where('tipo', CarnetMovimento::TIPO_SCALO)
            ->whereNotIn('id', CarnetMovimento::query()->withoutGlobalScopes()->whereNotNull('storno_di_id')->select('storno_di_id'))
            ->orderBy('id')->get();
        foreach ($scali as $scalo) {
            try {
                $this->storna($scalo, $operatore, 'Lezione annullata');
                $restituiti++;
            } catch (ValidationException) {
                // Carnet annullato o già pieno: non c'è niente da restituire
            }
        }

        return $restituiti;
    }

    /**
     * Rettifica manuale degli ingressi residui (positiva o negativa), con
     * una nota obbligatoria. Il saldo resta tra 0 e gli ingressi totali.
     */
    public function rettifica(Carnet $carnet, int $quantita, string $nota, ?Utente $operatore = null): CarnetMovimento
    {
        if ($quantita === 0) {
            throw ValidationException::withMessages(['quantita' => 'Indica quanti ingressi aggiungere o togliere.']);
        }

        return DB::transaction(function () use ($carnet, $quantita, $nota, $operatore): CarnetMovimento {
            /** @var Carnet $bloccato */
            $bloccato = Carnet::query()->withoutGlobalScopes()->whereKey($carnet->getKey())->lockForUpdate()->firstOrFail();

            if ($bloccato->stato === Carnet::STATO_ANNULLATO) {
                throw ValidationException::withMessages(['quantita' => 'Il carnet è annullato.']);
            }

            $residui = $bloccato->ingressi_residui + $quantita;
            if ($residui < 0 || $residui > $bloccato->ingressi_totali) {
                throw ValidationException::withMessages([
                    'quantita' => "Gli ingressi residui devono restare tra 0 e {$bloccato->ingressi_totali}.",
                ]);
            }

            $bloccato->ingressi_residui = $residui;
            $bloccato->stato = $this->statoCalcolato($bloccato);
            $bloccato->save();
            $carnet->setRawAttributes($bloccato->getAttributes(), true);

            return $this->movimento($bloccato, CarnetMovimento::TIPO_RETTIFICA, $quantita, $operatore, nota: $nota);
        });
    }

    /**
     * Annulla il carnet: non scala più ingressi. Se nessun ingresso è stato
     * usato, la sua quota non pagata che scade da oggi in poi si elimina
     * (resta se è pagata o già scaduta, come al ritiro da un corso); con
     * almeno un ingresso usato (scalato e non stornato) la quota resta da
     * pagare: il servizio è stato in parte goduto. Idempotente.
     * Restituisce le quote eliminate.
     */
    public function annulla(Carnet $carnet): int
    {
        return DB::transaction(function () use ($carnet): int {
            /** @var Carnet $bloccato */
            $bloccato = Carnet::query()->withoutGlobalScopes()->whereKey($carnet->getKey())->lockForUpdate()->firstOrFail();
            $eliminate = 0;
            if ($bloccato->stato !== Carnet::STATO_ANNULLATO) {
                $bloccato->forceFill(['stato' => Carnet::STATO_ANNULLATO])->save();
                if ($this->ingressiUsati($bloccato) === 0) {
                    $eliminate = $this->quote->eliminaNonPagateFuture($bloccato)->count();
                }
                if ($eliminate > 0 && $bloccato->quota_id !== null && ! Quota::ovunque()->whereKey($bloccato->quota_id)->exists()) {
                    $bloccato->forceFill(['quota_id' => null])->save();
                }
            }
            $carnet->setRawAttributes($bloccato->getAttributes(), true);

            return $eliminate;
        });
    }

    /** Ingressi scalati dal carnet e non stornati. */
    public function ingressiUsati(Carnet $carnet): int
    {
        return CarnetMovimento::query()->withoutGlobalScopes()
            ->where('carnet_id', $carnet->id)
            ->where('tipo', CarnetMovimento::TIPO_SCALO)
            ->whereNotIn('id', CarnetMovimento::query()->withoutGlobalScopes()
                ->where('carnet_id', $carnet->id)
                ->whereNotNull('storno_di_id')
                ->select('storno_di_id'))
            ->count();
    }

    /**
     * Carnet attivi con la scadenza passata → scaduti (comando
     * carnet:aggiorna-stati, ogni mattina). Restituisce quanti ne cambia.
     */
    public function aggiornaStati(?string $associazioneId = null): int
    {
        return Carnet::query()->withoutGlobalScopes()
            ->when($associazioneId !== null, fn ($q) => $q->where('associazione_id', $associazioneId))
            ->where('stato', Carnet::STATO_ATTIVO)
            ->whereNotNull('data_scadenza')
            ->whereDate('data_scadenza', '<', OraItaliana::oggi()->toDateString())
            ->update(['stato' => Carnet::STATO_SCADUTO, 'updated_at' => now()]);
    }

    /**
     * Stato dagli ingressi e dalla scadenza (l'annullo resta).
     */
    public function statoCalcolato(Carnet $carnet): string
    {
        return match (true) {
            $carnet->stato === Carnet::STATO_ANNULLATO => Carnet::STATO_ANNULLATO,
            $carnet->ingressi_residui <= 0 => Carnet::STATO_ESAURITO,
            $carnet->data_scadenza !== null && $carnet->data_scadenza->lt(OraItaliana::giorno()) => Carnet::STATO_SCADUTO,
            default => Carnet::STATO_ATTIVO,
        };
    }

    /** Impostazioni dei carnet, null se i corsi sono spenti. */
    private function impostazioni(Socio $socio): ?AsdSettings
    {
        return Associazione::query()->find($socio->associazione_id)?->corsi();
    }

    /**
     * Carnet (tra quelli bloccati) con uno scalo non stornato per la stessa
     * lezione o presenza.
     *
     * @param  Collection<int, Carnet>  $carnet
     */
    private function giaScalato(Collection $carnet, string $colonna, string $valore): ?Carnet
    {
        if ($carnet->isEmpty()) {
            return null;
        }

        $saldi = CarnetMovimento::query()->withoutGlobalScopes()
            ->whereIn('carnet_id', $carnet->modelKeys())
            ->where($colonna, $valore)
            ->whereIn('tipo', [CarnetMovimento::TIPO_SCALO, CarnetMovimento::TIPO_STORNO])
            ->groupBy('carnet_id')
            ->selectRaw('carnet_id, SUM(quantita) as saldo')
            ->toBase()
            ->get();

        foreach ($saldi as $riga) {
            if ((int) $riga->saldo < 0) {
                return $carnet->firstWhere('id', $riga->carnet_id);
            }
        }

        return null;
    }

    /**
     * Iscrizione attiva al corso della lezione con un abbonamento a periodo
     * (o senza piano) che copre il giorno della lezione.
     */
    public function copertoDaAbbonamento(Socio $socio, Evento $evento): bool
    {
        $giorno = $evento->data_evento->toDateString();

        return IscrizioneCorso::query()->withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('corso_id', $evento->corso_id)
            ->where('socio_id', $socio->id)
            ->where('stato', IscrizioneCorso::STATO_ATTIVA)
            ->where(fn ($q) => $q->whereNull('piano_id')
                ->orWhereIn('piano_id', PianoAbbonamento::query()->withoutGlobalScopes()->withTrashed()
                    ->where('tipo', PianoAbbonamento::TIPO_PERIODO)->select('id')))
            ->where(fn ($q) => $q->whereNull('data_inizio')->orWhereDate('data_inizio', '<=', $giorno))
            ->where(fn ($q) => $q->whereNull('data_fine')->orWhereDate('data_fine', '>=', $giorno))
            // Centro estivo a periodi: solo i giorni dei periodi scelti (le
            // settimane possono non essere contigue)
            ->where(fn ($q) => $q
                ->whereNotIn('id', IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()
                    ->where('associazione_id', $socio->associazione_id)->select('iscrizione_id'))
                ->orWhereIn('id', IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()
                    ->where('associazione_id', $socio->associazione_id)
                    ->whereDate('data_inizio', '<=', $giorno)
                    ->whereDate('data_fine', '>=', $giorno)
                    ->select('iscrizione_id')))
            ->exists();
    }

    /**
     * Carnet utilizzabile che scade prima (senza scadenza per ultimi), poi
     * il più vecchio.
     *
     * @param  Collection<int, Carnet>  $carnet
     * @param  callable(Carnet): bool  $ammesso
     */
    private function scegli(Collection $carnet, callable $ammesso, ?CarbonInterface $giorno = null): ?Carnet
    {
        return $carnet
            ->filter(fn (Carnet $c) => $c->isUtilizzabile($giorno) && $ammesso($c))
            ->sortBy(fn (Carnet $c) => [
                $c->data_scadenza === null ? 1 : 0,
                $c->data_scadenza?->toDateString() ?? '',
                $c->data_acquisto->toDateString(),
                (string) $c->id,
            ])
            ->first();
    }

    private function scala(Carnet $carnet, ?Utente $operatore, ?string $eventoId = null, ?string $presenzaId = null): CarnetMovimento
    {
        $carnet->ingressi_residui = $carnet->ingressi_residui - 1;
        $carnet->stato = $this->statoCalcolato($carnet);
        $carnet->save();

        return $this->movimento($carnet, CarnetMovimento::TIPO_SCALO, -1, $operatore, [
            'evento_id' => $eventoId,
            'presenza_sede_id' => $presenzaId,
            'chiave_scalo' => $eventoId !== null
                ? self::chiaveScalo((string) $carnet->socio_id, 'e', $eventoId)
                : ($presenzaId !== null ? self::chiaveScalo((string) $carnet->socio_id, 'p', $presenzaId) : null),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function movimento(Carnet $carnet, string $tipo, int $quantita, ?Utente $operatore, array $extra = [], ?string $nota = null): CarnetMovimento
    {
        return CarnetMovimento::query()->withoutGlobalScopes()->create($extra + [
            'associazione_id' => $carnet->associazione_id,
            'carnet_id' => $carnet->id,
            'tipo' => $tipo,
            'quantita' => $quantita,
            'registrato_da' => $operatore?->id,
            'nota' => $nota !== null ? mb_substr($nota, 0, 255) : null,
        ]);
    }
}
