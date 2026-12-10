<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * Compenso liquidato a un istruttore (modalità ASD/SSD, issue #83, fase 4):
 * ore registrate fino a fine periodo e non ancora liquidate, più la
 * percentuale sugli incassi dei suoi corsi nel periodo (base_percentuale).
 * Il pagamento crea un'uscita in prima nota con origine il compenso.
 */
class CompensoIstruttore extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** @var array<string, string> */
    public const METODI = [
        'bonifico' => 'Bonifico',
        'contanti' => 'Contanti',
        'assegno' => 'Assegno',
        'altro' => 'Altro',
    ];

    protected $table = 'compensi_istruttori';

    protected $fillable = [
        'associazione_id',
        'istruttore_id',
        'periodo_dal',
        'periodo_al',
        'ore_totali',
        'importo_ore',
        'base_percentuale',
        'importo_percentuale',
        'importo_totale',
        'data_pagamento',
        'metodo',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'periodo_dal' => 'date',
            'periodo_al' => 'date',
            'ore_totali' => 'decimal:2',
            'importo_ore' => 'decimal:2',
            'base_percentuale' => 'decimal:2',
            'importo_percentuale' => 'decimal:2',
            'importo_totale' => 'decimal:2',
            'data_pagamento' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Istruttore, $this>
     */
    public function istruttore(): BelongsTo
    {
        return $this->belongsTo(Istruttore::class, 'istruttore_id');
    }

    /**
     * @return HasMany<OraIstruttore, $this>
     */
    public function ore(): HasMany
    {
        return $this->hasMany(OraIstruttore::class, 'compenso_id');
    }

    /**
     * Uscita di prima nota generata dal pagamento.
     *
     * @return MorphOne<Movimento, $this>
     */
    public function movimento(): MorphOne
    {
        return $this->morphOne(Movimento::class, 'origine');
    }

    public function etichettaMetodo(): ?string
    {
        return $this->metodo !== null ? (self::METODI[$this->metodo] ?? $this->metodo) : null;
    }

    public function isPagato(): bool
    {
        return $this->data_pagamento !== null;
    }
}
