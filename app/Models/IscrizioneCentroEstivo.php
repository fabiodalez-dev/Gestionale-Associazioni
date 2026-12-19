<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Iscrizione di un socio (spesso un minore del nucleo) a un centro estivo
 * (#112): periodi e servizi scelti, ciascuno con il prezzo applicato, e il
 * totale, che diventa la quota collegata (quota_id). Un'iscrizione annullata
 * resta nello storico e libera i posti.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $centro_estivo_id
 * @property string $socio_id
 * @property string|null $quota_id
 * @property string $stato
 * @property string $totale
 * @property string|null $note
 * @property Carbon|null $annullata_il
 * @property-read CentroEstivo $centroEstivo
 * @property-read Socio|null $socio
 * @property-read Quota|null $quota
 */
class IscrizioneCentroEstivo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const STATO_ATTIVA = 'attiva';

    public const STATO_ANNULLATA = 'annullata';

    protected $table = 'iscrizioni_centri_estivi';

    protected $fillable = [
        'associazione_id',
        'centro_estivo_id',
        'socio_id',
        'quota_id',
        'stato',
        'totale',
        'note',
        'annullata_il',
    ];

    protected $attributes = [
        'stato' => self::STATO_ATTIVA,
    ];

    protected function casts(): array
    {
        return [
            'totale' => 'decimal:2',
            'annullata_il' => 'datetime',
        ];
    }

    public function isAttiva(): bool
    {
        return $this->stato === self::STATO_ATTIVA;
    }

    /**
     * @return BelongsTo<CentroEstivo, $this>
     */
    public function centroEstivo(): BelongsTo
    {
        return $this->belongsTo(CentroEstivo::class, 'centro_estivo_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Quota, $this>
     */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class, 'quota_id');
    }

    /**
     * @return BelongsToMany<PeriodoCentroEstivo, $this, IscrizioneCentroEstivoPeriodo>
     */
    public function periodi(): BelongsToMany
    {
        return $this->belongsToMany(PeriodoCentroEstivo::class, 'iscrizioni_centri_estivi_periodi', 'iscrizione_id', 'periodo_id')
            ->using(IscrizioneCentroEstivoPeriodo::class)
            ->withPivot('associazione_id', 'prezzo')
            ->orderBy('data_inizio');
    }

    /**
     * @return BelongsToMany<ServizioCentroEstivo, $this, IscrizioneCentroEstivoServizio>
     */
    public function servizi(): BelongsToMany
    {
        return $this->belongsToMany(ServizioCentroEstivo::class, 'iscrizioni_centri_estivi_servizi', 'iscrizione_id', 'servizio_id')
            ->using(IscrizioneCentroEstivoServizio::class)
            ->withPivot('associazione_id', 'prezzo', 'per_periodo', 'importo')
            ->orderBy('nome');
    }
}
