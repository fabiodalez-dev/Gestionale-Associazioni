<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\ConSocioPresente;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Socio in una squadra. L'allenatore e il dirigente gestiscono le convocazioni dall'area soci. */
class SquadraMembro extends Model
{
    use BelongsToAssociazione;
    use ConSocioPresente;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const ATLETA = 'atleta';

    public const ALLENATORE = 'allenatore';

    public const DIRIGENTE = 'dirigente';

    public const RUOLI = [
        self::ATLETA => 'Atleta',
        self::ALLENATORE => 'Allenatore',
        self::DIRIGENTE => 'Dirigente',
    ];

    /** Ruoli che convocano. */
    public const STAFF = [self::ALLENATORE, self::DIRIGENTE];

    protected $table = 'squadra_membri';

    protected $fillable = ['associazione_id', 'squadra_id', 'socio_id', 'ruolo', 'maglia'];

    protected function casts(): array
    {
        return ['maglia' => 'integer'];
    }

    /**
     * @return BelongsTo<Squadra, $this>
     */
    public function squadra(): BelongsTo
    {
        return $this->belongsTo(Squadra::class, 'squadra_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
