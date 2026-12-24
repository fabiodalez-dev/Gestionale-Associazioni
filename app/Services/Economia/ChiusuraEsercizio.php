<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Esercizio;
use App\Models\Movimento;
use App\Models\Utente;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chiusura e riapertura dell'esercizio (anno solare). La chiusura conserva
 * gli importi del rendiconto: spostare poi una categoria su un'altra voce
 * non cambia i numeri approvati.
 */
class ChiusuraEsercizio
{
    public function chiudi(Associazione $associazione, int $anno, ?string $riunioneId, Utente $utente): Esercizio
    {
        if ($anno >= (int) now('Europe/Rome')->format('Y')) {
            throw ValidationException::withMessages(['anno' => 'Si chiude solo un anno finito.']);
        }

        return DB::transaction(function () use ($associazione, $anno, $riunioneId, $utente): Esercizio {
            // Una chiusura alla volta per associazione
            Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
            if (Esercizio::chiusoIl($associazione->id, "{$anno}-12-31") !== null) {
                throw ValidationException::withMessages(['anno' => 'L\'esercizio è già chiuso.']);
            }

            return Esercizio::query()->create([
                'associazione_id' => $associazione->id,
                'dal' => "{$anno}-01-01",
                'al' => "{$anno}-12-31",
                'chiuso_il' => now(),
                'chiuso_da' => $utente->id,
                'riunione_id' => $riunioneId,
                'rendiconto' => (new RendicontoPerCassa($anno))->daConservare(),
            ]);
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
        // Si chiudono solo anni finiti: le scritture dell'anno in corso non aspettano nessuno
        if ((int) substr($giorno, 0, 4) >= (int) now('Europe/Rome')->format('Y')) {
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
