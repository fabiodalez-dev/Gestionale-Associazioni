<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ore di un istruttore (modalità ASD/SSD, issue #83, fase 4): da una
 * lezione svolta (origine "lezione", una sola riga per istruttore e
 * lezione) o inserite a mano. importo è fissato alla registrazione; le ore
 * con compenso_id sono liquidate e non si modificano più.
 */
class OraIstruttore extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const ORIGINE_LEZIONE = 'lezione';

    public const ORIGINE_MANUALE = 'manuale';

    /**
     * Letta dalle viste di istruttori e compensi.
     *
     * @api
     *
     * @var array<string, string>
     */
    public const ORIGINI = [
        self::ORIGINE_LEZIONE => 'Lezione',
        self::ORIGINE_MANUALE => 'Manuale',
    ];

    protected $table = 'ore_istruttori';

    protected $fillable = [
        'associazione_id',
        'istruttore_id',
        'corso_id',
        'evento_id',
        'data',
        'ore',
        'tariffa_applicata',
        'importo',
        'origine',
        'compenso_id',
        'note',
        'registrato_da',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'ore' => 'decimal:2',
            'tariffa_applicata' => 'decimal:2',
            'importo' => 'decimal:2',
        ];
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

    /**
     * @return BelongsTo<Evento, $this>
     */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }

    /**
     * @return BelongsTo<CompensoIstruttore, $this>
     */
    public function compenso(): BelongsTo
    {
        return $this->belongsTo(CompensoIstruttore::class, 'compenso_id');
    }

    /**
     * @param  Builder<OraIstruttore>  $query
     * @return Builder<OraIstruttore>
     */
    public function scopeDaLiquidare(Builder $query): Builder
    {
        return $query->whereNull('compenso_id');
    }

    public function isLiquidata(): bool
    {
        return $this->compenso_id !== null;
    }
}
