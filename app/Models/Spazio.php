<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spazio fisico dell'associazione (f.7 del piano "Organizzazione 3"):
 * sala, locale o area prenotabile internamente (f.8) e collegabile a
 * eventi (f.11), turni e attrezzature.
 */
class Spazio extends Model
{
    use NelPerimetroSede;

    /** Sede vuota = di tutta l'associazione, visibile anche agli utenti limitati a una sede. */
    public const SEDE_FACOLTATIVA = true;

    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    protected $table = 'spazi';

    protected $fillable = [
        'associazione_id',
        'nome',
        'descrizione',
        'capienza',
        'sede_id',
        'attivo',
        'prenotabile_soci',
        'soci_approvazione',
        'soci_dalle',
        'soci_alle',
        'soci_giorni',
        'soci_durata',
        'soci_anticipo_giorni',
        'soci_max_settimana',
        'soci_tariffa',
        'soci_ore_annullo',
        'soci_ore_pagamento',
        'soci_natura',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'prenotabile_soci' => false,
        'soci_approvazione' => false,
        'soci_durata' => 60,
        'soci_anticipo_giorni' => 30,
        'soci_tariffa' => 0,
        'soci_ore_annullo' => 24,
    ];

    protected static function booted(): void
    {
        // Sul calendario dei volontari il turno porta il nome dello spazio
        static::updated(function (self $spazio): void {
            if ($spazio->wasChanged('nome')) {
                Turno::query()->withoutGlobalScopes()->where('spazio_id', $spazio->id)->toBase()->increment('revisione');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'capienza' => 'integer',
            'attivo' => 'boolean',
            'prenotabile_soci' => 'boolean',
            'soci_approvazione' => 'boolean',
            'soci_giorni' => 'array',
            'soci_durata' => 'integer',
            'soci_anticipo_giorni' => 'integer',
            'soci_max_settimana' => 'integer',
            'soci_tariffa' => 'decimal:2',
            'soci_ore_annullo' => 'integer',
            'soci_ore_pagamento' => 'integer',
        ];
    }

    /**
     * @param  Builder<Spazio>  $query
     * @return Builder<Spazio>
     */
    public function scopeAttivi(Builder $query): Builder
    {
        return $query->where('attivo', true);
    }

    /**
     * @return BelongsTo<Sede, $this>
     */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /**
     * @return HasMany<PrenotazioneSpazio, $this>
     */
    public function prenotazioni(): HasMany
    {
        return $this->hasMany(PrenotazioneSpazio::class, 'spazio_id');
    }

    /**
     * @return HasMany<Evento, $this>
     */
    public function eventi(): HasMany
    {
        return $this->hasMany(Evento::class, 'spazio_id');
    }

    /**
     * @return HasMany<Attrezzatura, $this>
     */
    public function attrezzature(): HasMany
    {
        return $this->hasMany(Attrezzatura::class, 'spazio_id');
    }
}
