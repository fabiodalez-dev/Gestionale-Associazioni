<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Contatore progressivo delle ricevute per (associazione, anno), unico per
 * quote e prenotazioni. Usato da RicevutaService: la riga viene bloccata per
 * chiave unica prima di assegnare il numero.
 */
class RicevutaCounter extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'ricevuta_counters';

    protected $fillable = [
        'associazione_id',
        'anno',
        'ultimo_numero',
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'ultimo_numero' => 'integer',
        ];
    }
}
