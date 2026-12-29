<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Passaggio di consegne di chi lascia una carica: di chi è (la scheda da
 * socio, l'utente del gestionale o tutti e due) e la lista di ciò che ha in
 * mano. Chiuso, non cambia più: è il verbale.
 */
class PassaggioConsegne extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const APERTO = 'aperto';

    public const CHIUSO = 'chiuso';

    protected $table = 'passaggi_consegne';

    protected $attributes = ['stato' => self::APERTO];

    protected $fillable = ['associazione_id', 'socio_id', 'utente_id', 'persona', 'incarico', 'data', 'stato', 'note', 'chiuso_il', 'chiuso_da'];

    protected function casts(): array
    {
        return ['data' => 'date', 'chiuso_il' => 'datetime'];
    }

    public function chiuso(): bool
    {
        return $this->stato === self::CHIUSO;
    }

    /** @return BelongsTo<Utente, $this> */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class);
    }

    /** @return HasMany<VocePassaggioConsegne, $this> */
    public function voci(): HasMany
    {
        return $this->hasMany(VocePassaggioConsegne::class, 'passaggio_id')->orderBy('created_at')->orderBy('id');
    }
}
