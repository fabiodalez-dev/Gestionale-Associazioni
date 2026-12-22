<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Importo previsto per una categoria di prima nota in un anno.
 */
class VocePreventivo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'voci_preventivo';

    protected $fillable = [
        'associazione_id',
        'anno',
        'categoria_id',
        'importo',
        'nota',
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'importo' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<CategoriaMovimento, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaMovimento::class, 'categoria_id');
    }
}
