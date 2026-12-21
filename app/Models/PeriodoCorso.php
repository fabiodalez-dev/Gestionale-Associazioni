<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Periodo datato di un centro estivo (modalità ASD/SSD, issue #83): una
 * settimana o un turno, con le sue date, il prezzo e i posti (vuoti =
 * illimitati). I periodi di un corso possono non essere contigui;
 * all'iscrizione si scelgono quelli voluti (IscrizioneCorsoPeriodo).
 */
class PeriodoCorso extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use SoftDeletes;

    protected $table = 'periodi_corso';

    protected $fillable = [
        'associazione_id',
        'corso_id',
        'nome',
        'data_inizio',
        'data_fine',
        'prezzo',
        'posti',
    ];

    protected function casts(): array
    {
        return [
            'data_inizio' => 'date',
            'data_fine' => 'date',
            'prezzo' => 'decimal:2',
            'posti' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id')->withTrashed();
    }

    /** "Settimana 1 · 29/06–03/07/2026 · € 120,00". */
    public function etichetta(): string
    {
        return $this->nome.' · '.$this->data_inizio->format('d/m').'–'.$this->data_fine->format('d/m/Y')
            .' · € '.number_format((float) $this->prezzo, 2, ',', '.');
    }
}
