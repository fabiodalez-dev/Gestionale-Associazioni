<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uscita di prima nota, anche solo in parte, rendicontata su un bando.
 */
class SpesaBando extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'spese_bando';

    protected $fillable = [
        'associazione_id',
        'bando_id',
        'movimento_id',
        'voce',
        'importo',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Bando, $this>
     */
    public function bando(): BelongsTo
    {
        return $this->belongsTo(Bando::class, 'bando_id');
    }

    /**
     * @return BelongsTo<Movimento, $this>
     */
    public function movimento(): BelongsTo
    {
        return $this->belongsTo(Movimento::class, 'movimento_id');
    }
}
