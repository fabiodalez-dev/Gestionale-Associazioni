<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Materiale assegnato a un socio: prima prenotato, poi consegnato e, se
 * previsto, reso.
 */
class ConsegnaMateriale extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'consegne_materiale';

    protected $attributes = [
        'quantita' => 1,
    ];

    protected $fillable = [
        'associazione_id',
        'articolo_id',
        'socio_id',
        'taglia',
        'quantita',
        'consegnato_il',
        'reso_il',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'quantita' => 'integer',
            'consegnato_il' => 'date',
            'reso_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<ArticoloMateriale, $this>
     */
    public function articolo(): BelongsTo
    {
        return $this->belongsTo(ArticoloMateriale::class, 'articolo_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
