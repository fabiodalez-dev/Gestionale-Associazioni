<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Spatie\MediaLibrary\HasMedia;

/** Intervento fatto su un'attrezzatura: per un suo controllo o fuori programma. */
class InterventoAttrezzatura extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'interventi_attrezzatura';

    protected $fillable = [
        'associazione_id', 'attrezzatura_id', 'controllo_id', 'descrizione', 'data', 'costo', 'nota', 'scadenza_precedente', 'prossima_data', 'registrato_da',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'costo' => 'decimal:2',
            'scadenza_precedente' => 'date',
            'prossima_data' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Attrezzatura, $this>
     */
    public function attrezzatura(): BelongsTo
    {
        return $this->belongsTo(Attrezzatura::class, 'attrezzatura_id');
    }

    /**
     * Uscita in prima nota, anche se è di una sede che chi guarda non vede.
     *
     * @return MorphOne<Movimento, $this>
     */
    public function movimento(): MorphOne
    {
        return $this->morphOne(Movimento::class, 'origine')->withoutGlobalScope('sede');
    }
}
