<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Entrata o uscita di un minore, con chi lo ha accompagnato o ritirato. */
class MovimentoIngresso extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const ENTRATA = 'entrata';

    public const USCITA = 'uscita';

    protected $table = 'movimenti_ingresso';

    protected $fillable = ['associazione_id', 'socio_id', 'evento_id', 'tipo', 'registrato_il', 'con_chi', 'operatore'];

    protected $hidden = ['con_chi'];

    protected function casts(): array
    {
        return ['registrato_il' => 'datetime', 'con_chi' => 'encrypted'];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
