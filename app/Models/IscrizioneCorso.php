<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Iscrizione di un socio a un corso con un piano tariffario (#111). Le quote
 * generate portano corso_iscrizione_id. Il ritiro valorizza data_ritiro:
 * libera il posto e toglie le quote non pagate non ancora scadute.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $corso_id
 * @property string $piano_id
 * @property string $socio_id
 * @property Carbon $data_iscrizione
 * @property Carbon|null $data_ritiro
 * @property string|null $note
 * @property-read Corso $corso
 * @property-read PianoCorso $piano
 * @property-read Socio|null $socio
 * @property-read int $quote_count con withCount('quote')
 * @property-read int $quote_pagate_count con withCount nell'elenco degli iscritti
 * @property-read string|null $da_pagare con withSum nell'elenco degli iscritti
 */
class IscrizioneCorso extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;
    use NelPerimetroSedeTramite;

    protected $table = 'corsi_iscrizioni';

    protected $fillable = [
        'associazione_id',
        'corso_id',
        'piano_id',
        'socio_id',
        'data_iscrizione',
        'data_ritiro',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'data_iscrizione' => 'date',
            'data_ritiro' => 'date',
        ];
    }

    public function isRitirata(): bool
    {
        return $this->data_ritiro !== null;
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }

    /**
     * @return BelongsTo<PianoCorso, $this>
     */
    public function piano(): BelongsTo
    {
        return $this->belongsTo(PianoCorso::class, 'piano_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return HasMany<Quota, $this>
     */
    public function quote(): HasMany
    {
        return $this->hasMany(Quota::class, 'corso_iscrizione_id');
    }
}
