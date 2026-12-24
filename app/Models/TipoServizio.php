<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Servizio dato ai beneficiari: pacco alimentare, trasporto, doposcuola. */
class TipoServizio extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'tipi_servizio';

    protected $fillable = ['associazione_id', 'nome', 'unita', 'attivo'];

    protected function casts(): array
    {
        return ['attivo' => 'boolean'];
    }
}
