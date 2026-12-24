<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tipo di abilitazione, con la durata scelta dall'associazione. Di un tipo
 * riservato (casellario) si registra solo la data del controllo.
 */
class TipoAbilitazione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Voci tipiche da adattare: nome => riservata. Nessuna durata, la decide l'associazione. */
    public const TIPICHE = [
        'Primo soccorso' => false,
        'Uso del defibrillatore' => false,
        'Antincendio' => false,
        'Sicurezza alimentare' => false,
        'Patentino di allenatore' => false,
        'Certificato del casellario' => true,
    ];

    protected $table = 'tipi_abilitazione';

    protected $fillable = ['associazione_id', 'nome', 'durata_mesi', 'riservata'];

    protected function casts(): array
    {
        return ['durata_mesi' => 'integer', 'riservata' => 'boolean'];
    }

    /**
     * @return HasMany<Abilitazione, $this>
     */
    public function abilitazioni(): HasMany
    {
        return $this->hasMany(Abilitazione::class, 'tipo_id');
    }

    /**
     * @return BelongsToMany<Mansione, $this>
     */
    public function mansioni(): BelongsToMany
    {
        return $this->belongsToMany(Mansione::class, 'mansione_requisiti', 'tipo_id', 'mansione_id');
    }

    /**
     * @return BelongsToMany<Corso, $this>
     */
    public function corsi(): BelongsToMany
    {
        return $this->belongsToMany(Corso::class, 'corso_requisiti', 'tipo_id', 'corso_id');
    }
}
