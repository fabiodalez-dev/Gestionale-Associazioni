<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riepilogo settimanale via email: chi lo vuole, per quale associazione e in
 * che giorno. Senza riga la persona non ha ancora deciso: è spento e la
 * dashboard lo propone.
 */
class PreferenzaRiepilogo extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const GIORNI = [1 => 'Lunedì', 2 => 'Martedì', 3 => 'Mercoledì', 4 => 'Giovedì', 5 => 'Venerdì', 6 => 'Sabato', 7 => 'Domenica'];

    protected $table = 'preferenze_riepilogo';

    protected $fillable = ['associazione_id', 'utente_id', 'giorno', 'settimana'];

    protected function casts(): array
    {
        return ['giorno' => 'integer', 'settimana' => 'integer'];
    }

    /** Settimana di un giorno, es. 202652. */
    public static function settimana(Carbon $giorno): int
    {
        return (int) $giorno->format('oW');
    }

    /** @return BelongsTo<Utente, $this> */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'utente_id');
    }
}
