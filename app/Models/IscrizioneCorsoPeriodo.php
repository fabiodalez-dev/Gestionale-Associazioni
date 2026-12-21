<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periodo di un centro estivo scelto all'iscrizione (modalità ASD/SSD,
 * issue #83). Nome, date e prezzo sono quelli del momento dell'iscrizione:
 * un cambio di listino non tocca le iscrizioni già fatte.
 */
class IscrizioneCorsoPeriodo extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'iscrizioni_corso_periodi';

    protected $fillable = [
        'associazione_id',
        'iscrizione_id',
        'periodo_id',
        'nome',
        'data_inizio',
        'data_fine',
        'prezzo',
    ];

    protected function casts(): array
    {
        return [
            'data_inizio' => 'date',
            'data_fine' => 'date',
            'prezzo' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<IscrizioneCorso, $this>
     */
    public function iscrizione(): BelongsTo
    {
        return $this->belongsTo(IscrizioneCorso::class, 'iscrizione_id');
    }

    /** "Settimana 1 (29/06–03/07)". */
    public function etichetta(): string
    {
        return $this->nome.' ('.$this->data_inizio->format('d/m').'–'.$this->data_fine->format('d/m').')';
    }
}
