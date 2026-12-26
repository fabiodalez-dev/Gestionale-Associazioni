<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Plugin limitato ad alcuni tag o associazioni; senza riga vale in tutte.
 * Un tag o un'associazione eliminati restano nell'elenco senza effetto: così
 * togliere l'ultimo non riapre il plugin a tutti. Si legge da AmbitiPlugin.
 *
 * @property string $plugin
 * @property list<string> $tag id di TagAssociazione
 * @property list<string> $associazioni id di Associazione
 */
class AmbitoPlugin extends Model
{
    protected $table = 'ambiti_plugin';

    protected $primaryKey = 'plugin';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['plugin', 'tag', 'associazioni'];

    protected function casts(): array
    {
        return ['tag' => 'array', 'associazioni' => 'array'];
    }
}
