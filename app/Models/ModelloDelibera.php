<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Testo di delibera dell'associazione. Con un codice prende il posto del predefinito. */
class ModelloDelibera extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'modelli_delibera';

    protected $fillable = ['associazione_id', 'codice', 'nome', 'testo'];
}
