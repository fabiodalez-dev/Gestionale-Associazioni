<?php

namespace Plugin\RegistroVisite\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Una riga per associazione.
 *
 * @property string|null $nota
 */
class Impostazione extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'plugin_registro_visite_impostazioni';

    protected $fillable = ['nota'];
}
