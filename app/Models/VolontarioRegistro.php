<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Volontario iscritto nel registro (art. 17 comma 1 D.Lgs. 117/2017, D.M. 6
 * ottobre 2021). Le date di iscrizione e cancellazione sono quelle di inizio e
 * fine dell'attività.
 */
class VolontarioRegistro extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const SEZIONI = ['stabile' => 'Non occasionali', 'occasionale' => 'Occasionali'];

    protected $table = 'registro_volontari';

    protected $attributes = [
        'sezione' => 'stabile',
    ];

    protected $fillable = [
        'associazione_id',
        'numero',
        'sezione',
        'socio_id',
        'nome',
        'cognome',
        'codice_fiscale',
        'nato_a',
        'nato_il',
        'residenza',
        'iniziato_il',
        'cessato_il',
    ];

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'nato_il' => 'date',
            'iniziato_il' => 'date',
            'cessato_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * Una fine attività futura non toglie ancora il volontario.
     *
     * @param  Builder<VolontarioRegistro>  $query
     * @return Builder<VolontarioRegistro>
     */
    public function scopeAttivi(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('cessato_il')->orWhereDate('cessato_il', '>', OraItaliana::giorno()));
    }

    public function getNomeCompletoAttribute(): string
    {
        return trim($this->cognome.' '.$this->nome);
    }
}
