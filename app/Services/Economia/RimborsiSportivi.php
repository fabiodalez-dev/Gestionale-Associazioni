<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Istruttore;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Settings\RimborsiSportiviSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rimborsi forfettari dei volontari sportivi (art. 29 D.Lgs. 36/2021): al
 * massimo 400 euro al mese a persona, mai a chi ha un rapporto retribuito con
 * l'ente, da comunicare al Registro entro la fine del mese dopo il trimestre
 * dell'attività. Approvazione e pagamento sono quelli di RimborsiVolontari.
 */
class RimborsiSportivi
{
    public const LIMITE_MESE = 400;

    public function registra(Socio $socio, string $manifestazione, string $data, float $importo): RimborsoSpese
    {
        $associazione = Associazione::query()->findOrFail($socio->associazione_id);
        if ($associazione->impostazioni(RimborsiSportiviSettings::class)->delibera === '') {
            throw ValidationException::withMessages(['delibera' => 'Prima scrivi la delibera che ammette i rimborsi forfettari.']);
        }

        return DB::transaction(function () use ($socio, $manifestazione, $data, $importo): RimborsoSpese {
            // Due inserimenti insieme non superano il limite
            Socio::query()->whereKey($socio->id)->lockForUpdate()->first();
            self::rifiutaRetribuiti($socio);
            $giorno = Carbon::parse($data);
            $centesimi = fn (mixed $valore): int => (int) round((float) $valore * 100);
            $mese = $centesimi(RimborsoSpese::query()->where('tipo', RimborsoSpese::TIPO_FORFETTARIO)->where('socio_id', $socio->id)
                ->where('stato', '!=', RimborsoSpese::STATO_RIFIUTATO)
                ->whereDate('data_manifestazione', '>=', $giorno->copy()->startOfMonth())->whereDate('data_manifestazione', '<=', $giorno->copy()->endOfMonth())
                ->sum('totale'));
            if ($mese + $centesimi($importo) > self::LIMITE_MESE * 100) {
                throw ValidationException::withMessages(['importo' => 'I rimborsi forfettari arrivano al massimo a '.self::LIMITE_MESE.' € al mese per persona: nel mese ne risultano già '.number_format($mese / 100, 2, ',', '.').' €.']);
            }

            return RimborsoSpese::query()->create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'tipo' => RimborsoSpese::TIPO_FORFETTARIO,
                'descrizione' => 'Forfettario: '.$manifestazione,
                'manifestazione' => $manifestazione,
                'data_manifestazione' => $giorno->toDateString(),
                'voci' => [['data' => $giorno->toDateString(), 'descrizione' => $manifestazione, 'importo' => round($importo, 2), 'autocertificata' => false]],
                'totale' => round($importo, 2),
            ]);
        });
    }

    /** La qualifica di volontario non sta insieme a un rapporto retribuito con lo stesso ente. */
    public static function rifiutaRetribuiti(Socio $socio): void
    {
        $retribuito = Istruttore::query()->attivi()->where('tipo_rapporto', '!=', 'volontario')
            ->where(fn (Builder $q) => $q->where('socio_id', $socio->id)
                ->when(filled($socio->codice_fiscale), fn (Builder $q) => $q->orWhere('codice_fiscale', $socio->codice_fiscale)))
            ->exists();
        if ($retribuito) {
            throw ValidationException::withMessages(['socio_id' => $socio->nome_completo.' risulta fra gli istruttori con un rapporto retribuito: non può ricevere rimborsi forfettari da volontario.']);
        }
    }

    /**
     * Forfettari approvati o pagati per attività svolte nel trimestre.
     *
     * @return Collection<int, RimborsoSpese>
     */
    public function delTrimestre(int $anno, int $trimestre): Collection
    {
        $inizio = Carbon::create($anno, $trimestre * 3 - 2, 1)->startOfDay();

        return RimborsoSpese::query()->with(['socio' => fn ($q) => $q->withTrashed()])->where('tipo', RimborsoSpese::TIPO_FORFETTARIO)
            ->whereIn('stato', [RimborsoSpese::STATO_APPROVATO, RimborsoSpese::STATO_PAGATO])
            ->whereDate('data_manifestazione', '>=', $inizio)->whereDate('data_manifestazione', '<=', $inizio->copy()->addMonths(2)->endOfMonth())
            ->orderBy('data_manifestazione')->orderBy('created_at')->get();
    }

    /**
     * Cosa è stato comunicato: se dopo cambia una riga la comunicazione va rifatta.
     *
     * @param  iterable<RimborsoSpese>  $righe
     */
    public static function impronta(iterable $righe): string
    {
        return sha1(collect($righe)->map(fn (RimborsoSpese $r) => $r->id.'|'.number_format((float) $r->totale, 2, '.', ''))->sort()->implode("\n"));
    }

    /** Ultimo giorno per la comunicazione al Registro. */
    public static function entro(int $anno, int $trimestre): Carbon
    {
        return Carbon::create($anno, $trimestre * 3, 1)->addMonth()->endOfMonth()->startOfDay();
    }
}
