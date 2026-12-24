<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Link di accesso via email, monouso (AccessoConLink).
 */
class LinkAccesso extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'link_accesso';

    protected $fillable = ['associazione_id', 'guard', 'persona_id', 'token_hash', 'impronta', 'scade_il', 'usato_il'];

    protected $hidden = ['token_hash', 'impronta'];

    protected function casts(): array
    {
        return ['scade_il' => 'datetime', 'usato_il' => 'datetime'];
    }
}
