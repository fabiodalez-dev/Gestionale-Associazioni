<?php

namespace App\Services\CentriEstivi;

use App\Models\CentroEstivo;
use App\Models\IscrizioneCentroEstivo;
use App\Models\PeriodoCentroEstivo;
use App\Models\Quota;
use App\Models\ServizioCentroEstivo;
use App\Models\Socio;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Iscrizioni ai centri estivi (#112): scelta dei periodi e dei servizi,
 * calcolo del totale, controllo dei posti e quota da pagare.
 *
 * Regole:
 * - il totale è la somma dei prezzi dei periodi scelti più i servizi: un
 *   servizio "per periodo" costa il suo prezzo per ogni periodo scelto, uno
 *   "una tantum" una volta sola. Ogni scelta conserva il prezzo applicato:
 *   in modifica i periodi e i servizi già scelti tengono il loro prezzo, i
 *   nuovi prendono quello del listino;
 * - il totale diventa una quota non associativa (Quota::associativa false)
 *   dell'anno del centro, collegata all'iscrizione; con totale zero la quota
 *   non c'è;
 * - ogni operazione blocca la riga del centro: le iscrizioni dello stesso
 *   centro passano una alla volta, quindi il conteggio dei posti e il
 *   controllo del socio già iscritto non subiscono iscrizioni concorrenti;
 * - quota non pagata: la modifica aggiorna l'importo (l'estratto conto storna
 *   e riaddebita), l'annullamento la elimina; una quota eliminata a mano dal
 *   modulo quote viene ricreata alla modifica successiva con totale positivo;
 * - quota pagata (o con un pagamento online registrato): la modifica è
 *   ammessa solo se il totale non cambia (per esempio uno scambio di
 *   settimane con lo stesso prezzo); l'annullamento libera i posti ma lascia
 *   la quota pagata com'è, e l'eventuale rimborso si registra a parte.
 */
class IscrizioniCentroEstivo
{
    /**
     * @param  list<string>  $periodoIds
     * @param  list<string>  $servizioIds
     *
     * @throws IscrizioneCentroEstivoException
     */
    public function iscrivi(CentroEstivo $centro, Socio $socio, array $periodoIds, array $servizioIds, ?string $note = null): IscrizioneCentroEstivo
    {
        return DB::transaction(function () use ($centro, $socio, $periodoIds, $servizioIds, $note): IscrizioneCentroEstivo {
            $this->bloccaCentro($centro);

            $giaIscritto = IscrizioneCentroEstivo::query()
                ->withoutGlobalScope('sede')
                ->where('centro_estivo_id', $centro->id)
                ->where('socio_id', $socio->id)
                ->where('stato', IscrizioneCentroEstivo::STATO_ATTIVA)
                ->exists();
            if ($giaIscritto) {
                throw new IscrizioneCentroEstivoException("{$socio->nome_completo} è già iscritto a questo centro estivo: modifica l'iscrizione esistente per aggiungere periodi o servizi.");
            }

            [$periodi, $servizi] = $this->scelte($centro, $periodoIds, $servizioIds);
            $this->controllaPosti($periodi, null);

            $iscrizione = IscrizioneCentroEstivo::create([
                'associazione_id' => $centro->associazione_id,
                'centro_estivo_id' => $centro->id,
                'socio_id' => $socio->id,
                'stato' => IscrizioneCentroEstivo::STATO_ATTIVA,
                'note' => $note,
            ]);

            $totale = $this->salvaScelte($iscrizione, $periodi, $servizi, [], []);
            $iscrizione->totale = number_format($totale, 2, '.', '');
            $iscrizione->quota_id = $totale > 0 ? $this->creaQuota($centro, $iscrizione, $socio, $periodi, $servizi, $totale)->id : null;
            $iscrizione->save();

            return $iscrizione;
        });
    }

    /**
     * @param  list<string>  $periodoIds
     * @param  list<string>  $servizioIds
     *
     * @throws IscrizioneCentroEstivoException
     */
    public function modifica(IscrizioneCentroEstivo $iscrizione, array $periodoIds, array $servizioIds, ?string $note = null): IscrizioneCentroEstivo
    {
        return DB::transaction(function () use ($iscrizione, $periodoIds, $servizioIds, $note): IscrizioneCentroEstivo {
            $centro = $this->bloccaCentro($iscrizione->centroEstivo);
            $iscrizione = $this->bloccaIscrizione($iscrizione);

            if (! $iscrizione->isAttiva()) {
                throw new IscrizioneCentroEstivoException('L\'iscrizione è annullata e non si può modificare.');
            }

            [$periodi, $servizi] = $this->scelte($centro, $periodoIds, $servizioIds);
            $this->controllaPosti($periodi, $iscrizione->id);

            // Prezzi già applicati: restano per le scelte confermate
            $prezziPeriodi = DB::table('iscrizioni_centri_estivi_periodi')->where('iscrizione_id', $iscrizione->id)->pluck('prezzo', 'periodo_id')->all();
            $prezziServizi = DB::table('iscrizioni_centri_estivi_servizi')->where('iscrizione_id', $iscrizione->id)->pluck('prezzo', 'servizio_id')->all();
            $nuovoTotale = $this->calcolaTotale($periodi, $servizi, $prezziPeriodi, $prezziServizi);

            $quota = $iscrizione->quota_id !== null
                ? Quota::query()->withoutGlobalScopes()->whereKey($iscrizione->quota_id)->lockForUpdate()->first()
                : null;

            if ($quota !== null && $this->pagata($quota) && round($nuovoTotale, 2) !== round((float) $iscrizione->totale, 2)) {
                throw new IscrizioneCentroEstivoException('La quota dell\'iscrizione è già pagata: puoi cambiare periodi e servizi solo mantenendo lo stesso totale. Per un supplemento crea una quota a parte; per un rimborso annulla l\'iscrizione e registra il rimborso.');
            }

            $totale = $this->salvaScelte($iscrizione, $periodi, $servizi, $prezziPeriodi, $prezziServizi);
            $iscrizione->totale = number_format($totale, 2, '.', '');
            $iscrizione->note = $note;

            /** @var Socio $socio */
            $socio = $iscrizione->socio()->withTrashed()->firstOrFail();

            if ($quota === null && $totale > 0) {
                $iscrizione->quota_id = $this->creaQuota($centro, $iscrizione, $socio, $periodi, $servizi, $totale)->id;
            } elseif ($quota !== null && ! $this->pagata($quota)) {
                if ($totale > 0) {
                    $quota->update([
                        'importo' => $totale,
                        'note' => $this->descrizione($centro, $periodi, $servizi),
                    ]);
                } else {
                    $this->eliminaQuota($quota);
                    $iscrizione->quota_id = null;
                }
            }

            $iscrizione->save();

            return $iscrizione;
        });
    }

    /**
     * Annulla l'iscrizione e libera i posti. Restituisce true se la quota era
     * già pagata ed è rimasta (rimborso da registrare a parte).
     */
    public function annulla(IscrizioneCentroEstivo $iscrizione): bool
    {
        return DB::transaction(function () use ($iscrizione): bool {
            $this->bloccaCentro($iscrizione->centroEstivo);
            $iscrizione = $this->bloccaIscrizione($iscrizione);

            if (! $iscrizione->isAttiva()) {
                return false;
            }

            $quota = $iscrizione->quota_id !== null
                ? Quota::query()->withoutGlobalScopes()->whereKey($iscrizione->quota_id)->lockForUpdate()->first()
                : null;

            $quotaPagata = $quota !== null && $this->pagata($quota);
            if ($quota !== null && ! $quotaPagata) {
                $this->eliminaQuota($quota);
                $iscrizione->quota_id = null;
            }

            $iscrizione->stato = IscrizioneCentroEstivo::STATO_ANNULLATA;
            $iscrizione->annullata_il = now();
            $iscrizione->save();

            return $quotaPagata;
        });
    }

    /**
     * Totale di un'iscrizione: periodi più servizi. Un servizio per periodo
     * costa il suo prezzo per ogni periodo scelto. I prezzi già applicati
     * (per id) prevalgono su quelli del listino.
     *
     * @param  iterable<PeriodoCentroEstivo>  $periodi
     * @param  iterable<ServizioCentroEstivo>  $servizi
     * @param  array<string, mixed>  $prezziPeriodi
     * @param  array<string, mixed>  $prezziServizi
     */
    public function calcolaTotale(iterable $periodi, iterable $servizi, array $prezziPeriodi = [], array $prezziServizi = []): float
    {
        $totale = 0.0;
        $numeroPeriodi = 0;
        foreach ($periodi as $periodo) {
            $totale += (float) ($prezziPeriodi[$periodo->id] ?? $periodo->prezzo);
            $numeroPeriodi++;
        }
        foreach ($servizi as $servizio) {
            $totale += $this->importoServizio($servizio, (float) ($prezziServizi[$servizio->id] ?? $servizio->prezzo), $numeroPeriodi);
        }

        return round($totale, 2);
    }

    private function importoServizio(ServizioCentroEstivo $servizio, float $prezzo, int $numeroPeriodi): float
    {
        return round($servizio->per_periodo ? $prezzo * $numeroPeriodi : $prezzo, 2);
    }

    /** Quota pagata, anche solo online con la transazione registrata. */
    private function pagata(Quota $quota): bool
    {
        return $quota->isPagata() || filled($quota->gateway_transaction_id);
    }

    private function bloccaCentro(CentroEstivo $centro): CentroEstivo
    {
        return CentroEstivo::query()->whereKey($centro->getKey())->lockForUpdate()->firstOrFail();
    }

    private function bloccaIscrizione(IscrizioneCentroEstivo $iscrizione): IscrizioneCentroEstivo
    {
        return IscrizioneCentroEstivo::query()->withoutGlobalScope('sede')->whereKey($iscrizione->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Periodi e servizi scelti, solo del centro indicato.
     *
     * @param  list<string>  $periodoIds
     * @param  list<string>  $servizioIds
     * @return array{0: Collection<int, PeriodoCentroEstivo>, 1: Collection<int, ServizioCentroEstivo>}
     *
     * @throws IscrizioneCentroEstivoException
     */
    private function scelte(CentroEstivo $centro, array $periodoIds, array $servizioIds): array
    {
        $periodoIds = array_values(array_unique($periodoIds));
        $servizioIds = array_values(array_unique($servizioIds));

        $periodi = PeriodoCentroEstivo::query()
            ->where('centro_estivo_id', $centro->id)
            ->whereIn('id', $periodoIds)
            ->orderBy('data_inizio')
            ->get();
        if ($periodi->isEmpty() || $periodi->count() !== count($periodoIds)) {
            throw new IscrizioneCentroEstivoException('Scegli almeno un periodo del centro estivo.');
        }

        $servizi = ServizioCentroEstivo::query()
            ->where('centro_estivo_id', $centro->id)
            ->whereIn('id', $servizioIds)
            ->orderBy('nome')
            ->get();
        if ($servizi->count() !== count($servizioIds)) {
            throw new IscrizioneCentroEstivoException('Uno dei servizi scelti non appartiene a questo centro estivo.');
        }

        return [$periodi, $servizi];
    }

    /**
     * @param  Collection<int, PeriodoCentroEstivo>  $periodi
     *
     * @throws IscrizioneCentroEstivoException
     */
    private function controllaPosti(Collection $periodi, ?string $iscrizioneId): void
    {
        foreach ($periodi as $periodo) {
            if ($periodo->postiOccupati($iscrizioneId) >= $periodo->posti) {
                throw new IscrizioneCentroEstivoException("Posti esauriti per il periodo {$periodo->etichetta}.");
            }
        }
    }

    /**
     * Riscrive le scelte dell'iscrizione e restituisce il totale.
     *
     * @param  Collection<int, PeriodoCentroEstivo>  $periodi
     * @param  Collection<int, ServizioCentroEstivo>  $servizi
     * @param  array<string, mixed>  $prezziPeriodi
     * @param  array<string, mixed>  $prezziServizi
     */
    private function salvaScelte(IscrizioneCentroEstivo $iscrizione, Collection $periodi, Collection $servizi, array $prezziPeriodi, array $prezziServizi): float
    {
        $iscrizione->periodi()->sync($periodi->mapWithKeys(fn (PeriodoCentroEstivo $p) => [$p->id => [
            'associazione_id' => $iscrizione->associazione_id,
            'prezzo' => number_format((float) ($prezziPeriodi[$p->id] ?? $p->prezzo), 2, '.', ''),
        ]])->all());

        // Sync completo dei servizi: l'importo dipende dal numero di periodi
        $iscrizione->servizi()->detach();
        foreach ($servizi as $servizio) {
            $prezzo = (float) ($prezziServizi[$servizio->id] ?? $servizio->prezzo);
            $iscrizione->servizi()->attach($servizio->id, [
                'associazione_id' => $iscrizione->associazione_id,
                'prezzo' => number_format($prezzo, 2, '.', ''),
                'per_periodo' => $servizio->per_periodo,
                'importo' => number_format($this->importoServizio($servizio, $prezzo, $periodi->count()), 2, '.', ''),
            ]);
        }

        return $this->calcolaTotale($periodi, $servizi, $prezziPeriodi, $prezziServizi);
    }

    /**
     * @param  Collection<int, PeriodoCentroEstivo>  $periodi
     * @param  Collection<int, ServizioCentroEstivo>  $servizi
     */
    private function creaQuota(CentroEstivo $centro, IscrizioneCentroEstivo $iscrizione, Socio $socio, Collection $periodi, Collection $servizi, float $totale): Quota
    {
        // Da pagare entro l'inizio del primo periodo, mai prima di oggi
        $inizio = $periodi->min('data_inizio');
        $scadenza = $inizio instanceof Carbon && $inizio->isAfter(today()) ? $inizio : today();

        return Quota::create([
            'associazione_id' => $iscrizione->associazione_id,
            'socio_id' => $socio->id,
            'anno' => $centro->anno,
            'importo' => $totale,
            'data_scadenza' => $scadenza->toDateString(),
            'stato' => Quota::STATO_DA_PAGARE,
            'tipo' => mb_substr('Centro estivo '.$centro->nome, 0, 100),
            'associativa' => false,
            'note' => $this->descrizione($centro, $periodi, $servizi),
        ]);
    }

    /**
     * @param  Collection<int, PeriodoCentroEstivo>  $periodi
     * @param  Collection<int, ServizioCentroEstivo>  $servizi
     */
    private function descrizione(CentroEstivo $centro, Collection $periodi, Collection $servizi): string
    {
        $testo = "Iscrizione al centro estivo {$centro->nome}. Periodi: ".$periodi->map(fn (PeriodoCentroEstivo $p) => $p->etichetta)->join(', ').'.';
        if ($servizi->isNotEmpty()) {
            $testo .= ' Servizi: '.$servizi->pluck('nome')->join(', ').'.';
        }

        return $testo;
    }

    /** Quota non pagata: si elimina, l'estratto conto la storna. */
    private function eliminaQuota(Quota $quota): void
    {
        $quota->delete();
    }
}
