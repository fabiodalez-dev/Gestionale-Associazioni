<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pagamento creato su Satispay e non ancora concluso: il gestionale lo
 * ricontrolla, perché la notifica può non arrivare.
 */
class PagamentoSatispay extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'pagamenti_satispay';

    protected $fillable = [
        'associazione_id',
        'pagamento_id',
        'chiuso_il',
    ];

    protected function casts(): array
    {
        return [
            'chiuso_il' => 'datetime',
        ];
    }
}
