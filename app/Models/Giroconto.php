<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Denaro spostato fra due conti. Non è un movimento di prima nota: non è
 * né entrata né uscita, quindi non tocca rendiconto, IVA e report.
 */
class Giroconto extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'giroconti';

    protected $fillable = ['associazione_id', 'da_conto_id', 'a_conto_id', 'data', 'importo', 'descrizione', 'registrato_da'];

    protected function casts(): array
    {
        return ['data' => 'date', 'importo' => 'decimal:2'];
    }

    /** @return BelongsTo<Conto, $this> */
    public function da(): BelongsTo
    {
        return $this->belongsTo(Conto::class, 'da_conto_id');
    }

    /** @return BelongsTo<Conto, $this> */
    public function a(): BelongsTo
    {
        return $this->belongsTo(Conto::class, 'a_conto_id');
    }
}
