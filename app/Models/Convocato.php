<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\ConSocioPresente;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Atleta convocato, con la sua risposta o quella del tutore. */
class Convocato extends Model
{
    use BelongsToAssociazione;
    use ConSocioPresente;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const IN_ATTESA = 'in_attesa';

    public const PRESENTE = 'presente';

    public const ASSENTE = 'assente';

    /** @api usata nelle viste */
    public const STATI = [
        self::IN_ATTESA => 'Non ha risposto',
        self::PRESENTE => 'Ci sarà',
        self::ASSENTE => 'Non ci sarà',
    ];

    protected $table = 'convocati';

    protected $fillable = [
        'associazione_id', 'convocazione_id', 'socio_id', 'stato', 'motivo', 'risposto_da', 'risposto_il', 'promemoria_il',
    ];

    protected $attributes = ['stato' => self::IN_ATTESA];

    protected function casts(): array
    {
        return ['risposto_il' => 'datetime', 'promemoria_il' => 'date'];
    }

    /**
     * @return BelongsTo<Convocazione, $this>
     */
    public function convocazione(): BelongsTo
    {
        return $this->belongsTo(Convocazione::class, 'convocazione_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
