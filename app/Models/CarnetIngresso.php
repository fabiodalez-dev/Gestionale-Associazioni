<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ingresso scalato da un carnet al check-in con la tessera (issue #102).
 * Uno per socio e per evento (indice unico evento_id + socio_id): una
 * seconda scansione non scala niente.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $carnet_id
 * @property string|null $evento_id
 * @property string $socio_id
 * @property Carbon $usato_at
 * @property string|null $operatore_id
 */
class CarnetIngresso extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'carnet_ingressi';

    protected $fillable = [
        'associazione_id',
        'carnet_id',
        'evento_id',
        'socio_id',
        'usato_at',
        'operatore_id',
    ];

    protected function casts(): array
    {
        return [
            'usato_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Evento, $this>
     */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }
}
