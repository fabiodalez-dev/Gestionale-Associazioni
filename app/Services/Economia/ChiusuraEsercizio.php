<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Esercizio;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Models\Utente;
use App\Settings\EnteSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chiusura e riapertura dell'esercizio (CalendarioEsercizi). La chiusura conserva
 * gli importi del rendiconto: spostare poi una categoria su un'altra voce
 * non cambia i numeri approvati.
 */
class ChiusuraEsercizio
{
    public function chiudi(Associazione $associazione, int $anno, ?string $riunioneId, Utente $utente): Esercizio
    {
        return DB::transaction(function () use ($associazione, $anno, $riunioneId, $utente): Esercizio {
            // Una chiusura alla volta per associazione
            $calendario = CalendarioEsercizi::per(Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first());
            if (! $calendario->finito($anno)) {
                throw ValidationException::withMessages(['anno' => 'Si chiude solo un esercizio finito.']);
            }
            [$dal, $al] = $calendario->giorni($anno);
            if (Esercizio::query()->chiusi()->whereDate('dal', '<=', $al)->whereDate('al', '>=', $dal)->exists()) {
                throw ValidationException::withMessages(['anno' => 'L\'esercizio è già chiuso.']);
            }

            return Esercizio::query()->create([
                'associazione_id' => $associazione->id,
                'dal' => $dal,
                'al' => $al,
                'chiuso_il' => now(),
                'chiuso_da' => $utente->id,
                'riunione_id' => $riunioneId,
                'rendiconto' => (new RendicontoPerCassa($anno, $calendario))->daConservare(),
            ]);
        });
    }

    /**
     * Cambia il mese di inizio dall'esercizio che finisce nell'anno (0 = da
     * sempre). Gli esercizi chiusi e quelli con i saldi già scritti non si spostano.
     */
    public function cambiaPeriodo(Associazione $associazione, int $anno, int $mese): CalendarioEsercizi
    {
        return DB::transaction(function () use ($associazione, $anno, $mese): CalendarioEsercizi {
            // Stesso blocco della chiusura
            $associazione = Associazione::query()->whereKey($associazione->id)->lockForUpdate()->firstOrFail();
            $prima = CalendarioEsercizi::per($associazione);
            $dopo = $prima->conCambio($anno, $mese);
            foreach (Esercizio::query()->chiusi()->get() as $chiuso) {
                if ($dopo->giorni($chiuso->al->year) !== [$chiuso->dal->toDateString(), $chiuso->al->toDateString()]) {
                    throw ValidationException::withMessages(['dal_esercizio' => 'L\'esercizio '.$chiuso->etichetta().' è chiuso: scegli un esercizio successivo.']);
                }
            }
            $conSaldi = RendicontoCassa::query()->where(fn ($q) => $q->whereNotNull('saldo_cassa')->orWhereNotNull('saldo_banca'))->orderBy('anno')->pluck('anno');
            foreach ($conSaldi as $a) {
                if (! $dopo->al((int) $a)->equalTo($prima->al((int) $a))) {
                    throw ValidationException::withMessages(['dal_esercizio' => "Per l'esercizio {$prima->etichetta((int) $a)} hai già scritto cassa e banca al {$prima->al((int) $a)->format('d/m/Y')}: svuota quei saldi, poi cambia il periodo."]);
                }
            }
            $associazione->impostazioni(EnteSettings::class)->aggiorna(['esercizio_cambi' => $dopo->cambi()]);

            return $dopo;
        });
    }

    public function riapri(Esercizio $esercizio, string $motivo, Utente $utente): void
    {
        DB::transaction(function () use ($esercizio, $motivo, $utente): void {
            $bloccato = Esercizio::query()->lockForUpdate()->findOrFail($esercizio->id);
            if ($bloccato->riaperto_il !== null) {
                throw ValidationException::withMessages(['motivo' => 'L\'esercizio è già stato riaperto.']);
            }
            $bloccato->update(['riaperto_il' => now(), 'riaperto_da' => $utente->id, 'motivo_riapertura' => $motivo]);
        });
    }

    /**
     * Rifiuta la scrittura di un movimento in un esercizio chiuso. Contano la
     * data vecchia e quella nuova; restano liberi i collegamenti (origine,
     * raccolta fondi) che non toccano gli importi.
     */
    public static function controlla(Movimento $movimento): void
    {
        if ($movimento->exists && $movimento->isDirty() && ! $movimento->isDirty(['associazione_id', 'tipo', 'importo', 'data', 'categoria_id', 'descrizione', 'metodo', 'natura', 'sede_id', 'progetto_id', 'aliquota_iva', 'natura_iva', 'imponibile', 'imposta', 'imposta_detraibile'])) {
            return;
        }
        $associazioneId = $movimento->associazione_id ?? Movimento::currentAssociazioneId();
        $date = array_unique(array_filter([
            $movimento->exists ? (string) $movimento->getRawOriginal('data') : null,
            $movimento->data->toDateString(),
        ]));
        foreach ($associazioneId === null ? [] : $date as $giorno) {
            self::controllaGiorno((string) $associazioneId, $giorno);
        }
    }

    /** Rifiuta una scrittura datata in un esercizio chiuso. Da chiamare in transazione. */
    public static function controllaGiorno(string $associazioneId, string $giorno): void
    {
        $giorno = Carbon::parse($giorno)->toDateString();
        // Si chiudono solo esercizi finiti: le scritture di quello in corso non aspettano nessuno
        $calendario = CalendarioEsercizi::per(Associazione::query()->find($associazioneId));
        if ($giorno >= $calendario->dal($calendario->corrente())->toDateString()) {
            return;
        }
        // Stesso blocco di chiudi(): una scrittura in corso finisce prima della chiusura o la vede
        Associazione::query()->whereKey($associazioneId)->sharedLock()->value('id');
        $chiuso = Esercizio::chiusoIl($associazioneId, $giorno, blocca: true);
        if ($chiuso !== null) {
            throw ValidationException::withMessages(['data' => 'L\'esercizio '.$chiuso->etichetta().' è chiuso: i suoi movimenti non si cambiano più. Usa una data successiva o chiedi al presidente di riaprirlo.']);
        }
    }
}
