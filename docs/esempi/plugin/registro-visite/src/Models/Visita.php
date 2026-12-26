<?php

namespace Plugin\RegistroVisite\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Socio;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Con BelongsToAssociazione ogni associazione vede e scrive solo le sue righe.
 *
 * @property string $socio_id
 * @property Carbon $giorno
 * @property string|null $nota
 */
class Visita extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'plugin_registro_visite_visite';

    protected $fillable = ['socio_id', 'giorno', 'nota'];

    protected function casts(): array
    {
        return ['giorno' => 'date'];
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }
}
