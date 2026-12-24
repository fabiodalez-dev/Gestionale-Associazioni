<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Squadra o gruppo agonistico, con atleti e staff scelti tra i soci. */
class Squadra extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'squadre';

    protected $fillable = ['associazione_id', 'nome', 'disciplina', 'categoria', 'attiva'];

    protected $attributes = ['attiva' => true];

    protected function casts(): array
    {
        return ['attiva' => 'boolean'];
    }

    /**
     * @return HasMany<SquadraMembro, $this>
     */
    public function membri(): HasMany
    {
        return $this->hasMany(SquadraMembro::class, 'squadra_id');
    }

    /**
     * @return HasMany<Convocazione, $this>
     */
    public function convocazioni(): HasMany
    {
        return $this->hasMany(Convocazione::class, 'squadra_id');
    }
}
