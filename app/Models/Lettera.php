<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lettera su carta a un gruppo di soci (LettereService).
 */
class Lettera extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'lettere';

    protected $fillable = ['associazione_id', 'oggetto', 'testo', 'creata_da'];

    /** @return HasMany<LetteraDestinatario, $this> */
    public function destinatari(): HasMany
    {
        return $this->hasMany(LetteraDestinatario::class, 'lettera_id');
    }

    /** @return BelongsTo<Utente, $this> */
    public function creataDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'creata_da');
    }
}
