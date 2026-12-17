<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Servizio opzionale scelto all'iscrizione a un corso (modalità ASD/SSD,
 * issue #83, fase 7). Nome, prezzo e modalità sono quelli del momento
 * dell'iscrizione: un cambio di listino non tocca le iscrizioni già fatte.
 */
class IscrizioneCorsoServizio extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'iscrizioni_corso_servizi';

    protected $fillable = [
        'associazione_id',
        'iscrizione_id',
        'servizio_id',
        'nome',
        'prezzo',
        'per_periodo',
    ];

    protected function casts(): array
    {
        return [
            'prezzo' => 'decimal:2',
            'per_periodo' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<IscrizioneCorso, $this>
     */
    public function iscrizione(): BelongsTo
    {
        return $this->belongsTo(IscrizioneCorso::class, 'iscrizione_id');
    }

    /** Importo per l'iscrizione: prezzo, per il numero di periodi se vale a periodo. */
    public function importo(int $periodi): float
    {
        return round((float) $this->prezzo * ($this->per_periodo ? max(1, $periodi) : 1), 2);
    }
}
