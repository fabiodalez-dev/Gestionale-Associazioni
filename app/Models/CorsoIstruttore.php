<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Istruttore assegnato a un corso (modalità ASD/SSD, issue #83, fase 4).
 * Tariffa e percentuale vuote = quelle dell'istruttore.
 */
class CorsoIstruttore extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'corso_istruttore';

    protected $fillable = [
        'associazione_id',
        'corso_id',
        'istruttore_id',
        'tariffa_oraria',
        'percentuale',
    ];

    protected function casts(): array
    {
        return [
            'tariffa_oraria' => 'decimal:2',
            'percentuale' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }

    /**
     * @return BelongsTo<Istruttore, $this>
     */
    public function istruttore(): BelongsTo
    {
        return $this->belongsTo(Istruttore::class, 'istruttore_id');
    }
}
