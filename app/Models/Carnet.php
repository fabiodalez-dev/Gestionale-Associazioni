<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Carnet di ingressi di un socio (modalità ASD/SSD, issue #83). Gli
 * ingressi residui sono il saldo dei movimenti (CarnetMovimento) e si
 * modificano solo da CarnetService, sotto lock. Con corso_id vale solo per
 * le lezioni di quel corso.
 */
class Carnet extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const STATO_ATTIVO = 'attivo';

    public const STATO_ESAURITO = 'esaurito';

    public const STATO_SCADUTO = 'scaduto';

    public const STATO_ANNULLATO = 'annullato';

    /** @var array<string, string> */
    public const STATI = [
        self::STATO_ATTIVO => 'Attivo',
        self::STATO_ESAURITO => 'Esaurito',
        self::STATO_SCADUTO => 'Scaduto',
        self::STATO_ANNULLATO => 'Annullato',
    ];

    protected $table = 'carnet';

    /** @var array<string, mixed> */
    protected $attributes = [
        'stato' => self::STATO_ATTIVO,
    ];

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'piano_id',
        'corso_id',
        'nome',
        'ingressi_totali',
        'ingressi_residui',
        'data_acquisto',
        'data_scadenza',
        'stato',
        'quota_id',
    ];

    protected function casts(): array
    {
        return [
            'ingressi_totali' => 'integer',
            'ingressi_residui' => 'integer',
            'data_acquisto' => 'date',
            'data_scadenza' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<PianoAbbonamento, $this>
     */
    public function piano(): BelongsTo
    {
        return $this->belongsTo(PianoAbbonamento::class, 'piano_id');
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }

    /**
     * @return BelongsTo<Quota, $this>
     */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class, 'quota_id');
    }

    /**
     * @return HasMany<CarnetMovimento, $this>
     */
    public function movimenti(): HasMany
    {
        return $this->hasMany(CarnetMovimento::class, 'carnet_id');
    }

    /**
     * Carnet da cui si possono scalare ingressi oggi: attivi, con ingressi
     * e non scaduti.
     *
     * @param  Builder<Carnet>  $query
     * @return Builder<Carnet>
     */
    public function scopeUtilizzabili(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('stato'), self::STATO_ATTIVO)
            ->where($query->qualifyColumn('ingressi_residui'), '>', 0)
            ->where(fn (Builder $q) => $q->whereNull($query->qualifyColumn('data_scadenza'))
                ->orWhereDate($query->qualifyColumn('data_scadenza'), '>=', OraItaliana::oggi()->toDateString()));
    }

    /** Vale oggi, o nel giorno indicato anche se poi è scaduto. */
    public function isUtilizzabile(?CarbonInterface $giorno = null): bool
    {
        return in_array($this->stato, [self::STATO_ATTIVO, self::STATO_SCADUTO], true)
            && $this->ingressi_residui > 0
            && ($this->data_scadenza === null || $this->data_scadenza->gte($giorno ?? OraItaliana::giorno()));
    }

    public function etichettaStato(): string
    {
        return self::STATI[$this->stato] ?? (string) $this->stato;
    }
}
