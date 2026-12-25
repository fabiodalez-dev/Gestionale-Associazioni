<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Archivio preparato in coda: tutti i dati dell'associazione, oppure il
 * fascicolo contabile di un esercizio (campo tipo). La riga
 * resta come traccia di chi l'ha chiesto, i file si cancellano dopo un giorno.
 */
class Esportazione extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    /** @api etichette per le viste */
    public const STATI = ['in_coda' => 'In coda', 'in_corso' => 'In preparazione', 'pronta' => 'Pronta', 'scaduta' => 'Cancellata', 'errore' => 'Non riuscita'];

    /** Ore in cui si può scaricare. */
    public const ORE = 24;

    public const COMPLETA = 'completa';

    public const FASCICOLO = 'fascicolo';

    protected $table = 'esportazioni';

    protected $attributes = ['tipo' => self::COMPLETA];

    protected $fillable = ['associazione_id', 'utente_id', 'tipo', 'anno', 'richiesta_da', 'stato', 'avanzamento', 'parti', 'scade_il'];

    protected function casts(): array
    {
        return ['avanzamento' => 'array', 'parti' => 'array', 'scade_il' => 'datetime', 'anno' => 'integer'];
    }

    /** @return BelongsTo<Utente, $this> */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'utente_id');
    }

    /** @return BelongsTo<Associazione, $this> */
    public function associazione(): BelongsTo
    {
        return $this->belongsTo(Associazione::class, 'associazione_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInPreparazione(Builder $query): Builder
    {
        return $query->whereIn('stato', ['in_coda', 'in_corso']);
    }

    public function scaricabile(): bool
    {
        return $this->stato === 'pronta' && $this->scade_il?->isFuture() === true;
    }

    /** Cartella dei file sul disco privato. */
    public function cartella(): string
    {
        return 'esportazioni/'.$this->id;
    }
}
