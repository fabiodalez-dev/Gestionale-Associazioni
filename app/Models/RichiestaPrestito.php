<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\ChiestaDaUnSocio;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prestito chiesto da un socio. In attesa sta in fila, dal più vecchio;
 * approvata tiene da parte un pezzo finché non viene consegnato.
 */
class RichiestaPrestito extends Model
{
    use BelongsToAssociazione;
    use ChiestaDaUnSocio;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const ATTESA = 'attesa';

    public const APPROVATA = 'approvata';

    public const CONSEGNATA = 'consegnata';

    public const RIFIUTATA = 'rifiutata';

    public const ANNULLATA = 'annullata';

    public const APERTE = [self::ATTESA, self::APPROVATA];

    protected $table = 'richieste_prestito';

    protected $attributes = ['stato' => self::ATTESA, 'da_tutore' => false];

    protected $fillable = [
        'associazione_id', 'attrezzatura_id', 'socio_id', 'account_id', 'da_tutore', 'stato', 'nota', 'risposta', 'chiusa_il', 'prestito_id',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['nota', 'risposta'];

    protected function casts(): array
    {
        return ['da_tutore' => 'boolean', 'chiusa_il' => 'datetime'];
    }

    /** @return BelongsTo<Attrezzatura, $this> */
    public function attrezzatura(): BelongsTo
    {
        return $this->belongsTo(Attrezzatura::class);
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }
}
