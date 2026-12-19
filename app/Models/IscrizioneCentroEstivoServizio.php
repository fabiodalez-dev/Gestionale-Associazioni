<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Servizio scelto da un'iscrizione a un centro estivo (#112): prezzo al
 * momento della scelta, se vale per periodo e importo addebitato (prezzo ×
 * periodi scelti, oppure il prezzo se una tantum). PK composita
 * iscrizione_id + servizio_id.
 *
 * @property string $iscrizione_id
 * @property string $servizio_id
 * @property string $associazione_id
 * @property string $prezzo
 * @property bool $per_periodo
 * @property string $importo
 */
class IscrizioneCentroEstivoServizio extends Pivot
{
    use BelongsToAssociazione;

    protected $table = 'iscrizioni_centri_estivi_servizi';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'iscrizione_id',
        'servizio_id',
        'associazione_id',
        'prezzo',
        'per_periodo',
        'importo',
    ];

    protected function casts(): array
    {
        return [
            'prezzo' => 'decimal:2',
            'per_periodo' => 'boolean',
            'importo' => 'decimal:2',
        ];
    }
}
