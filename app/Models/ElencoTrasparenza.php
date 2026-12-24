<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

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

    protected $table = 'elenchi_trasparenza';

    protected $fillable = ['associazione_id', 'tipo', 'anno', 'pubblicato_il', 'pubblicato_da'];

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

    /** L'obbligo è certo solo per i contributi: i compensi dipendono dalle entrate dell'ente. */
    public function obbligatorio(): bool
    {
        return $this->tipo === self::CONTRIBUTI && $this->totale() >= self::SOGLIA_CONTRIBUTI;
    }

    /** Termine per pubblicare: 30 giugno dell'anno dopo. */
    public function entro(): Carbon
    {
        return Carbon::create($this->anno + 1, 6, 30);
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return array_values(self::query()->with('voci')->where('tipo', self::CONTRIBUTI)->whereNull('pubblicato_il')->get()
            ->filter(fn (self $e) => $e->obbligatorio() && $e->entro()->betweenIncluded($dal, $al))
            ->map(fn (self $e) => [
                'titolo' => "Pubblicare i contributi pubblici del {$e->anno}",
                'dettaglio' => number_format($e->totale(), 2, ',', '.').' € ricevuti',
                'data' => $e->entro(),
                'url' => route('elenchi-trasparenza.index', ['anno' => $e->anno]),
            ])->all());
    }
}
