<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Com'è andato un turno secondo uno dei volontari. Non finisce nel registro attività. */
class TurnoContributo extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'turni_contributi';

    protected $fillable = ['associazione_id', 'turno_id', 'socio_id', 'testo'];

    /** @return BelongsTo<Turno, $this> */
    public function turno(): BelongsTo
    {
        return $this->belongsTo(Turno::class);
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }
}
