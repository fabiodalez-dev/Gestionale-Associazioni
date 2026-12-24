<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ore proposte dall'istruttore dall'area soci (sostituzioni, riunioni, ore
 * fuori calendario). La segreteria le approva, e solo allora diventano
 * OraIstruttore, o le rifiuta con un motivo.
 */
class PropostaOre extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const STATO_IN_ATTESA = 'in_attesa';

    public const STATO_APPROVATA = 'approvata';

    public const STATO_RIFIUTATA = 'rifiutata';

    protected $table = 'proposte_ore';

    /** @var array<string, mixed> */
    protected $attributes = ['stato' => self::STATO_IN_ATTESA];

    protected $fillable = ['associazione_id', 'istruttore_id', 'corso_id', 'data', 'ore', 'note', 'stato', 'motivo', 'valutata_at'];

    protected function casts(): array
    {
        return ['data' => 'date', 'ore' => 'decimal:2', 'valutata_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Istruttore, $this>
     */
    public function istruttore(): BelongsTo
    {
        return $this->belongsTo(Istruttore::class, 'istruttore_id');
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }
}
