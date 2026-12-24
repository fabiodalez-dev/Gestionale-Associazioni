<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Conta della cassa: contato e atteso in quel momento, poi non cambiano. */
class ContaCassa extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'conte_cassa';

    protected $fillable = ['associazione_id', 'conto_id', 'data', 'contato', 'atteso', 'nota', 'registrata_da'];

    protected function casts(): array
    {
        return ['data' => 'date', 'contato' => 'decimal:2', 'atteso' => 'decimal:2'];
    }

    public function differenza(): float
    {
        return round((float) $this->contato - (float) $this->atteso, 2);
    }

    /** @return BelongsTo<Utente, $this> */
    public function registrataDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrata_da');
    }
}
