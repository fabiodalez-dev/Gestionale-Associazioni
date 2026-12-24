<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un servizio dato a un beneficiario in un giorno. */
class Intervento extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'interventi';

    protected $fillable = ['associazione_id', 'beneficiario_id', 'tipo_servizio_id', 'progetto_id', 'socio_id', 'data', 'quantita', 'registrato_da'];

    protected function casts(): array
    {
        return ['data' => 'date', 'quantita' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<TipoServizio, $this>
     */
    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoServizio::class, 'tipo_servizio_id');
    }

    /**
     * @return BelongsTo<Progetto, $this>
     */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
