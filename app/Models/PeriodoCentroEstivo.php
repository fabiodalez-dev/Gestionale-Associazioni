<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Periodo di un centro estivo (#112), di solito una settimana: date, posti
 * disponibili e prezzo. I posti contano solo le iscrizioni attive.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $centro_estivo_id
 * @property string $nome
 * @property Carbon $data_inizio
 * @property Carbon $data_fine
 * @property int $posti
 * @property string $prezzo
 * @property-read CentroEstivo $centroEstivo
 */
class PeriodoCentroEstivo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    protected $table = 'centri_estivi_periodi';

    protected $fillable = [
        'associazione_id',
        'centro_estivo_id',
        'nome',
        'data_inizio',
        'data_fine',
        'posti',
        'prezzo',
    ];

    protected function casts(): array
    {
        return [
            'data_inizio' => 'date',
            'data_fine' => 'date',
            'posti' => 'integer',
            'prezzo' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<CentroEstivo, $this>
     */
    public function centroEstivo(): BelongsTo
    {
        return $this->belongsTo(CentroEstivo::class, 'centro_estivo_id');
    }

    /**
     * Tutte le iscrizioni che hanno scelto il periodo, anche annullate.
     *
     * @return BelongsToMany<IscrizioneCentroEstivo, $this, IscrizioneCentroEstivoPeriodo>
     */
    public function iscrizioni(): BelongsToMany
    {
        return $this->belongsToMany(IscrizioneCentroEstivo::class, 'iscrizioni_centri_estivi_periodi', 'periodo_id', 'iscrizione_id')
            ->using(IscrizioneCentroEstivoPeriodo::class)
            ->withPivot('associazione_id', 'prezzo');
    }

    /**
     * Iscrizioni attive che occupano un posto del periodo, anche quelle dei
     * soci fuori dal perimetro di sede dell'utente: i posti sono di tutti.
     */
    public function postiOccupati(?string $esclusaIscrizioneId = null): int
    {
        return $this->iscrizioni()
            ->withoutGlobalScope('sede')
            ->where('iscrizioni_centri_estivi.stato', IscrizioneCentroEstivo::STATO_ATTIVA)
            ->when($esclusaIscrizioneId !== null, fn ($q) => $q->where('iscrizioni_centri_estivi.id', '!=', $esclusaIscrizioneId))
            ->count();
    }

    /** Periodo con le date, es. "Settimana 1 (15/06 – 19/06)". */
    public function getEtichettaAttribute(): string
    {
        return $this->nome.' ('.$this->data_inizio->format('d/m').' – '.$this->data_fine->format('d/m').')';
    }
}
