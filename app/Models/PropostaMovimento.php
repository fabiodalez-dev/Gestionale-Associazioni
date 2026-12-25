<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una data di un movimento ricorrente, da registrare in prima nota. Una sola
 * per voce e per giorno (vincolo nel database).
 */
class PropostaMovimento extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const PERIMETRO_TRAMITE = 'ricorrente';

    public const DA_REGISTRARE = 'da_registrare';

    public const REGISTRATA = 'registrata';

    public const SALTATA = 'saltata';

    protected $table = 'proposte_movimento';

    protected $attributes = ['stato' => self::DA_REGISTRARE];

    protected $fillable = ['associazione_id', 'ricorrente_id', 'data', 'stato', 'movimento_id'];

    protected function casts(): array
    {
        return ['data' => 'date'];
    }

    /**
     * @param  Builder<PropostaMovimento>  $query
     * @return Builder<PropostaMovimento>
     */
    public function scopeDaRegistrare(Builder $query): Builder
    {
        return $query->where('stato', self::DA_REGISTRARE);
    }

    /** @return BelongsTo<MovimentoRicorrente, $this> */
    public function ricorrente(): BelongsTo
    {
        return $this->belongsTo(MovimentoRicorrente::class, 'ricorrente_id');
    }
}
