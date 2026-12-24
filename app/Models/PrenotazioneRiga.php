<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Tariffa o extra scelti in una prenotazione, con nome e prezzo di quel momento. */
class PrenotazioneRiga extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'prenotazione_righe';

    protected $fillable = ['associazione_id', 'prenotazione_id', 'tariffa_id', 'nome', 'prezzo', 'quantita', 'extra'];

    protected function casts(): array
    {
        return ['prezzo' => 'decimal:2', 'quantita' => 'integer', 'extra' => 'boolean'];
    }
}
