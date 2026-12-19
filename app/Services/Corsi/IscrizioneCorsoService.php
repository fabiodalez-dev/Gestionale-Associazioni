<?php

namespace App\Services\Corsi;

use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\PianoCorso;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Soci\SocioActivityLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Iscrizione dei soci ai corsi e ritiro (#111, parte della #83).
 *
 * L'iscrizione con un piano tariffario genera le quote da pagare, quote
 * normali con il loro flusso di pagamento, ricevuta, prima nota ed estratto
 * conto, legate all'iscrizione da quote.corso_iscrizione_id:
 * - mensile: una quota per ogni mese del periodo del corso, a partire dal
 *   mese dell'iscrizione;
 * - trimestrale: una quota per ogni blocco di tre mesi a partire dal mese di
 *   inizio del corso (l'ultimo può essere più corto), a partire da quello in
 *   cui cade l'iscrizione;
 * - stagionale: una quota sola;
 * - rateizzato: una quota per rata, con importo e scadenza del piano.
 * Ogni quota scade all'inizio del suo periodo (o alla scadenza della rata),
 * ma mai prima della data di iscrizione; una scadenza calcolata (mesi,
 * trimestri, stagione) che cade in un giorno di chiusura slitta al primo
 * giorno aperto, come le altre quote, mentre le scadenze delle rate, scelte
 * a mano nel piano, restano quelle. L'anno delle quote è quello di inizio
 * della stagione del corso.
 *
 * Il ritiro libera il posto ed elimina le quote non pagate con scadenza da
 * oggi in poi; restano quelle pagate e quelle già scadute.
 */
class IscrizioneCorsoService
{
    private const MESI = [
        1 => 'gennaio', 2 => 'febbraio', 3 => 'marzo', 4 => 'aprile', 5 => 'maggio', 6 => 'giugno',
        7 => 'luglio', 8 => 'agosto', 9 => 'settembre', 10 => 'ottobre', 11 => 'novembre', 12 => 'dicembre',
    ];

    public function __construct(
        private readonly CalendarioAperture $calendario,
        private readonly SocioActivityLogger $activityLogger,
    ) {}

    /**
     * Quote che l'iscrizione alla data indicata genererebbe con il piano,
     * prima dello slittamento per i giorni di chiusura.
     *
     * @return list<array{descrizione: string, importo: float, scadenza: Carbon}>
     */
    public function scadenzario(Corso $corso, PianoCorso $piano, CarbonInterface $dataIscrizione): array
    {
        $iscrizione = Carbon::instance($dataIscrizione)->startOfDay();
        $inizio = $corso->data_inizio->copy()->startOfDay();
        $fine = $corso->data_fine->copy()->startOfDay();
        $scadenza = fn (CarbonInterface $data): Carbon => Carbon::instance($data->max($iscrizione))->startOfDay();

        if ($iscrizione->gt($fine)) {
            return [];
        }

        return match ($piano->tipo) {
            PianoCorso::TIPO_MENSILE, PianoCorso::TIPO_TRIMESTRALE => $this->periodi($piano, $inizio, $fine, $iscrizione, $scadenza),
            PianoCorso::TIPO_STAGIONALE => [[
                'descrizione' => 'stagione '.$corso->stagione,
                'importo' => round((float) $piano->importo, 2),
                'scadenza' => $scadenza($inizio),
            ]],
            default => $this->rate($piano, $scadenza),
        };
    }

    /**
     * Iscrive il socio con il piano e genera le sue quote. Il corso resta
     * bloccato per tutta l'operazione: due iscrizioni concorrenti non
     * superano i posti e lo stesso socio non entra due volte.
     *
     * @throws IscrizioneCorsoException
     */
    public function iscrivi(Corso $corso, Socio $socio, PianoCorso $piano, CarbonInterface $data, ?string $note = null): IscrizioneCorso
    {
        return DB::transaction(function () use ($corso, $socio, $piano, $data, $note): IscrizioneCorso {
            $bloccato = Corso::query()->whereKey($corso->getKey())->lockForUpdate()->first();

            if ($bloccato === null) {
                throw new IscrizioneCorsoException('Il corso non esiste più.');
            }
            if (! $bloccato->attivo) {
                throw new IscrizioneCorsoException('Il corso non è attivo: riattivalo per iscrivere nuovi soci.');
            }

            $piano = $bloccato->piani()->whereKey($piano->getKey())->first();
            if ($piano === null || ! $piano->attivo) {
                throw new IscrizioneCorsoException('Il piano tariffario scelto non è attivo per questo corso.');
            }

            $voci = $this->scadenzario($bloccato, $piano, $data);
            if ($voci === []) {
                throw new IscrizioneCorsoException('Il corso è terminato il '.$bloccato->data_fine->format('d/m/Y').': non si possono aggiungere iscritti.');
            }

            if ($bloccato->iscrizioniAttive()->where('socio_id', $socio->id)->exists()) {
                throw new IscrizioneCorsoException("{$socio->nome_completo} è già iscritto al corso.");
            }

            if ($bloccato->posti_massimi !== null && $bloccato->iscrizioniAttive()->count() >= $bloccato->posti_massimi) {
                throw new IscrizioneCorsoException("Posti esauriti: il corso ha {$bloccato->posti_massimi} posti, tutti occupati.");
            }

            $iscrizione = IscrizioneCorso::query()->create([
                'associazione_id' => $bloccato->associazione_id,
                'corso_id' => $bloccato->id,
                'piano_id' => $piano->id,
                'socio_id' => $socio->id,
                'data_iscrizione' => Carbon::instance($data)->toDateString(),
                'note' => $note,
            ]);

            $prefisso = 'Corso '.Str::limit($bloccato->nome, 40, '…').' – ';
            $slitta = $piano->tipo !== PianoCorso::TIPO_RATEIZZATO;

            foreach ($voci as $voce) {
                Quota::query()->create([
                    'associazione_id' => $bloccato->associazione_id,
                    'socio_id' => $socio->id,
                    'anno' => $bloccato->annoStagione(),
                    'importo' => $voce['importo'],
                    'data_scadenza' => ($slitta
                        ? $this->calendario->slittaSeChiuso($voce['scadenza'], $socio->sede_id, $socio->associazione_id)
                        : $voce['scadenza'])->toDateString(),
                    'stato' => Quota::STATO_DA_PAGARE,
                    'tipo' => mb_substr($prefisso.$voce['descrizione'], 0, 100),
                    'corso_iscrizione_id' => $iscrizione->id,
                ]);
            }

            $totale = array_sum(array_column($voci, 'importo'));
            $this->activityLogger->log(
                $socio,
                'Iscrizione corso',
                sprintf(
                    'Iscritto al corso «%s» (%s) con il piano %s: %d %s per € %s.',
                    $bloccato->nome,
                    $bloccato->stagione,
                    mb_strtolower($piano->etichetta()),
                    count($voci),
                    count($voci) === 1 ? 'quota' : 'quote',
                    number_format($totale, 2, ',', '.'),
                ),
                ['corso_id' => $bloccato->id, 'iscrizione_id' => $iscrizione->id],
            );

            return $iscrizione;
        });
    }

    /**
     * Ritira il socio dal corso: libera il posto ed elimina le quote non
     * pagate con scadenza da oggi in poi (le quote lette sotto lock, come
     * l'eliminazione dall'elenco delle quote, così un pagamento online
     * concorrente non si perde). Restituisce il numero di quote eliminate.
     */
    public function ritira(IscrizioneCorso $iscrizione): int
    {
        return DB::transaction(function () use ($iscrizione): int {
            $bloccata = IscrizioneCorso::query()->withoutGlobalScope('sede')
                ->whereKey($iscrizione->getKey())
                ->lockForUpdate()
                ->first();

            if ($bloccata === null || $bloccata->isRitirata()) {
                return 0;
            }

            $oggi = now()->startOfDay();
            $bloccata->update(['data_ritiro' => $oggi->toDateString()]);

            $quote = Quota::query()->withoutGlobalScope('sede')
                ->where('corso_iscrizione_id', $bloccata->id)
                ->whereNull('data_pagamento')
                ->whereNull('gateway_transaction_id')
                ->whereDate('data_scadenza', '>=', $oggi->toDateString())
                ->lockForUpdate()
                ->get();

            $quote->each(fn (Quota $quota) => $quota->delete());

            $socio = $bloccata->socio()->withTrashed()->first();
            $corso = $bloccata->corso()->first();
            if ($socio !== null) {
                $this->activityLogger->log(
                    $socio,
                    'Ritiro dal corso',
                    sprintf(
                        'Ritirato dal corso «%s» (%s): %s.',
                        $corso->nome ?? 'corso',
                        $corso->stagione ?? '',
                        $quote->isEmpty() ? 'nessuna quota da annullare' : $quote->count().' '.($quote->count() === 1 ? 'quota non pagata eliminata' : 'quote non pagate eliminate'),
                    ),
                    ['corso_id' => $bloccata->corso_id, 'iscrizione_id' => $bloccata->id],
                );
            }

            return $quote->count();
        });
    }

    /**
     * Mesi o trimestri del periodo del corso che terminano dalla data di
     * iscrizione in poi.
     *
     * @param  callable(CarbonInterface): Carbon  $scadenza
     * @return list<array{descrizione: string, importo: float, scadenza: Carbon}>
     */
    private function periodi(PianoCorso $piano, Carbon $inizio, Carbon $fine, Carbon $iscrizione, callable $scadenza): array
    {
        $mensile = $piano->tipo === PianoCorso::TIPO_MENSILE;
        $mesi = $mensile ? 1 : 3;
        $voci = [];
        $numero = 1;

        for ($cursore = $inizio->copy()->startOfMonth(); $cursore->lte($fine); $cursore->addMonthsNoOverflow($mesi), $numero++) {
            $daGiorno = $cursore->copy()->max($inizio);
            $aGiorno = $cursore->copy()->addMonthsNoOverflow($mesi)->subDay()->min($fine);

            if ($aGiorno->lt($iscrizione)) {
                continue;
            }

            $voci[] = [
                'descrizione' => $mensile
                    ? $this->mese($daGiorno, true)
                    : "{$numero}° trimestre, ".$this->intervalloMesi($daGiorno, $aGiorno),
                'importo' => round((float) $piano->importo, 2),
                'scadenza' => $scadenza($daGiorno),
            ];
        }

        return $voci;
    }

    /**
     * @param  callable(CarbonInterface): Carbon  $scadenza
     * @return list<array{descrizione: string, importo: float, scadenza: Carbon}>
     */
    private function rate(PianoCorso $piano, callable $scadenza): array
    {
        $rate = collect($piano->rate ?? [])->sortBy('scadenza')->values();

        return $rate->map(fn (array $rata, int $i) => [
            'descrizione' => 'rata '.($i + 1).' di '.$rate->count(),
            'importo' => round((float) $rata['importo'], 2),
            'scadenza' => $scadenza(Carbon::parse($rata['scadenza'])),
        ])->all();
    }

    private function mese(CarbonInterface $data, bool $conAnno): string
    {
        return self::MESI[$data->month].($conAnno ? ' '.$data->year : '');
    }

    /** "ottobre–dicembre 2026", "novembre 2026–gennaio 2027", "giugno 2027". */
    private function intervalloMesi(CarbonInterface $da, CarbonInterface $a): string
    {
        if ($da->format('Y-m') === $a->format('Y-m')) {
            return $this->mese($da, true);
        }

        return $this->mese($da, $da->year !== $a->year).'–'.$this->mese($a, true);
    }
}
