<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Elenco di un anno da pubblicare in Trasparenza: contributi pubblici
 * ricevuti (legge 124/2017, art. 1, commi 125-129) o compensi (art. 14,
 * comma 2, Codice del Terzo settore). È sul sito solo se pubblicato_il c'è.
 */
class ElencoTrasparenza extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const CONTRIBUTI = 'contributi';

    public const COMPENSI = 'compensi';

    public const TIPI = [self::CONTRIBUTI => 'Contributi pubblici', self::COMPENSI => 'Compensi'];

    /** Da questo totale compreso i contributi dell'anno vanno pubblicati (circolare Ministero del lavoro 2/2019). */
    public const SOGLIA_CONTRIBUTI = 10000;

    /**
     * Voci del rendiconto con i contributi di enti pubblici. Restano fuori i
     * contratti (sono corrispettivi) e il cinque per mille (è un beneficio
     * generale, con le sue regole): circolare Ministero del lavoro 6/2021.
     */
    private const VOCI_CONTRIBUTI = ['A.8', 'B.4'];

    protected $table = 'elenchi_trasparenza';

    protected $fillable = ['associazione_id', 'tipo', 'anno', 'pubblicato_il', 'pubblicato_da', 'indirizzo_esterno'];

    protected function casts(): array
    {
        return ['anno' => 'integer', 'pubblicato_il' => 'datetime'];
    }

    /** @return HasMany<VoceTrasparenza, $this> */
    public function voci(): HasMany
    {
        return $this->hasMany(VoceTrasparenza::class, 'elenco_id')->orderBy('incassato_il')->orderBy('created_at')->orderBy('id');
    }

    public function totale(): float
    {
        return round((float) $this->voci->sum(fn (VoceTrasparenza $v) => (float) $v->importo), 2);
    }

    /** Come totale(), ma con gli importi che ci sono adesso in prima nota. */
    public function totaleAttuale(): float
    {
        return round((float) $this->voci->sum(fn (VoceTrasparenza $v) => $v->importoAttuale($this->anno)), 2);
    }

    /**
     * Contributi pubblici incassati nell'anno secondo la prima nota e non
     * ancora nell'elenco. Una voce scritta a mano con lo stesso importo e lo
     * stesso giorno vale come già inserita.
     *
     * @return Collection<int, Movimento>
     */
    public static function contributiFuoriElenco(int $anno, ?self $elenco): Collection
    {
        $voci = $elenco === null ? collect() : $elenco->voci->toBase();
        $collegati = $voci->pluck('movimento_id')->filter()->all();
        $aMano = $voci->whereNull('movimento_id')->where('da_prima_nota', false)->map(fn (VoceTrasparenza $v) => $v->importo.'|'.$v->incassato_il?->toDateString())->countBy()->all();

        return Movimento::query()->where('tipo', Movimento::TIPO_ENTRATA)
            ->whereDate('data', '>=', "{$anno}-01-01")->whereDate('data', '<=', "{$anno}-12-31")
            ->whereHas('categoria', fn ($q) => $q->whereIn('voce_rendiconto', self::VOCI_CONTRIBUTI))
            ->whereNotIn('id', $collegati)
            ->orderBy('data')->orderBy('id')->get()->toBase()
            ->reject(function (Movimento $m) use (&$aMano): bool {
                $chiave = $m->importo.'|'.$m->data->toDateString();
                if (($aMano[$chiave] ?? 0) === 0) {
                    return false;
                }
                $aMano[$chiave]--;

                return true;
            })->values();
    }

    /** Termine per pubblicare i contributi di un anno: 30 giugno dell'anno dopo. */
    public static function termine(int $anno): Carbon
    {
        return Carbon::create($anno + 1, 6, 30);
    }

    /** È sul sito dell'associazione, non su un altro indirizzo. */
    public function sulSito(): bool
    {
        return $this->pubblicato_il !== null && $this->indirizzo_esterno === null;
    }

    /** L'obbligo è certo solo per i contributi: i compensi dipendono dalle entrate dell'ente. */
    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $voci = [];
        $elenchi = self::query()->with('voci.movimento')->where('tipo', self::CONTRIBUTI)->get()->keyBy('anno');
        for ($anno = max(2018, (int) $dal->format('Y') - 1); $anno <= min(OraItaliana::oggi()->year, (int) $al->format('Y') - 1); $anno++) {
            $elenco = $elenchi->get($anno);
            $fuori = self::contributiFuoriElenco($anno, $elenco);
            $totale = ($elenco?->totaleAttuale() ?? 0.0) + (float) $fuori->sum(fn (Movimento $m) => (float) $m->importo);
            $pubblicato = $elenco?->pubblicato_il !== null;
            // Un elenco già pubblicato va corretto anche se il totale giusto è sotto la soglia
            $daCorreggere = $pubblicato && $elenco->voci->contains(fn (VoceTrasparenza $v) => $v->diversaDallaPrimaNota());
            if (($totale < self::SOGLIA_CONTRIBUTI && ! $daCorreggere) || ($pubblicato && ! $daCorreggere && $fuori->isEmpty()) || ! self::termine($anno)->betweenIncluded($dal, $al)) {
                continue;
            }
            $voci[] = [
                'titolo' => $pubblicato ? "Aggiornare i contributi pubblici del {$anno} già pubblicati" : "Pubblicare i contributi pubblici del {$anno}",
                'dettaglio' => number_format($totale, 2, ',', '.').' € ricevuti',
                'data' => self::termine($anno),
                'url' => route('elenchi-trasparenza.index', ['anno' => $anno]),
            ];
        }

        return $voci;
    }
}
