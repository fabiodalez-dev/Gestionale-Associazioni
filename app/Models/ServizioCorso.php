<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Servizio opzionale di un corso o centro estivo (modalità ASD/SSD, issue
 * #83, fase 7): mensa, pre/post orario, trasporto… Si sceglie
 * all'iscrizione e si aggiunge alla quota, al prezzo fisso o per ogni
 * periodo dell'iscrizione.
 */
class ServizioCorso extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use SoftDeletes;

    protected $table = 'servizi_corso';

    /** @var array<string, mixed> */
    protected $attributes = [
        'per_periodo' => true,
        'attivo' => true,
    ];

    protected $fillable = [
        'associazione_id',
        'corso_id',
        'nome',
        'prezzo',
        'per_periodo',
        'attivo',
    ];

    protected function casts(): array
    {
        return [
            'prezzo' => 'decimal:2',
            'per_periodo' => 'boolean',
            'attivo' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id')->withTrashed();
    }

    /** "Mensa · € 5,00 a periodo" o "Trasporto · € 30,00". */
    public function etichetta(): string
    {
        return $this->nome.' · € '.number_format((float) $this->prezzo, 2, ',', '.').($this->per_periodo ? ' a periodo' : '');
    }
}
