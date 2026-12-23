<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uscita di prima nota, anche solo in parte, pagata con il cinque per mille.
 */
class SpesaCinquePerMille extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'spese_cinque_per_mille';

    protected $fillable = [
        'associazione_id',
        'contributo_id',
        'movimento_id',
        'macrovoce',
        'importo',
        'descrizione',
        'da_accantonamento',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
            'da_accantonamento' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ContributoCinquePerMille, $this>
     */
    public function contributo(): BelongsTo
    {
        return $this->belongsTo(ContributoCinquePerMille::class, 'contributo_id');
    }

    /**
     * @return BelongsTo<Movimento, $this>
     */
    public function movimento(): BelongsTo
    {
        return $this->belongsTo(Movimento::class, 'movimento_id');
    }
}
