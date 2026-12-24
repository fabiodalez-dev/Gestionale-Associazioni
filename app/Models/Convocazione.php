<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Gara o partita a cui la squadra convoca i suoi atleti. Gli orari sono quelli scritti, senza fuso. */
class Convocazione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'convocazioni';

    protected $fillable = [
        'associazione_id', 'squadra_id', 'titolo', 'luogo', 'ritrovo', 'inizio', 'rispondi_entro',
        'note', 'annullata', 'risultato', 'creata_da',
    ];

    protected $attributes = ['annullata' => false];

    protected function casts(): array
    {
        return ['ritrovo' => 'datetime', 'inizio' => 'datetime', 'rispondi_entro' => 'date', 'annullata' => 'boolean'];
    }

    /**
     * @return BelongsTo<Squadra, $this>
     */
    public function squadra(): BelongsTo
    {
        return $this->belongsTo(Squadra::class, 'squadra_id');
    }

    /**
     * @return HasMany<Convocato, $this>
     */
    public function convocati(): HasMany
    {
        return $this->hasMany(Convocato::class, 'convocazione_id');
    }
}
