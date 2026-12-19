<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Periodo scelto da un'iscrizione a un centro estivo (#112), con il prezzo
 * applicato al momento della scelta. PK composita iscrizione_id + periodo_id.
 *
 * @property string $iscrizione_id
 * @property string $periodo_id
 * @property string $associazione_id
 * @property string $prezzo
 */
class IscrizioneCentroEstivoPeriodo extends Pivot
{
    use BelongsToAssociazione;

    protected $table = 'iscrizioni_centri_estivi_periodi';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'iscrizione_id',
        'periodo_id',
        'associazione_id',
        'prezzo',
    ];

    protected function casts(): array
    {
        return [
            'prezzo' => 'decimal:2',
        ];
    }
}
