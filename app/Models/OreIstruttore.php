<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riga del registro ore di un istruttore (#103): data, ore (anche frazioni,
 * es. 1,5), evento facoltativo. La tariffa applicata resta sulla riga e il
 * compenso (ore × tariffa) si ricalcola a ogni salvataggio dalla riga
 * stessa, mai dalla tariffa attuale dell'istruttore.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $istruttore_id
 * @property string|null $evento_id
 * @property Carbon $data
 * @property string $ore
 * @property string $tariffa_oraria
 * @property string $compenso
 * @property string|null $descrizione
 * @property-read Istruttore $istruttore
 * @property-read Evento|null $evento
 */
class OreIstruttore extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    protected $table = 'ore_istruttori';

    protected $fillable = [
        'associazione_id',
        'istruttore_id',
        'evento_id',
        'data',
        'ore',
        'tariffa_oraria',
        'descrizione',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'ore' => 'decimal:2',
            'tariffa_oraria' => 'decimal:2',
            'compenso' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (OreIstruttore $riga): void {
            $riga->compenso = self::calcolaCompenso($riga->ore, $riga->tariffa_oraria);
        });
    }

    /** Compenso arrotondato al centesimo, come stringa decimale. */
    public static function calcolaCompenso(string|float|int $ore, string|float|int $tariffa): string
    {
        return number_format(round((float) $ore * (float) $tariffa, 2), 2, '.', '');
    }

    /**
     * @return BelongsTo<Istruttore, $this>
     */
    public function istruttore(): BelongsTo
    {
        return $this->belongsTo(Istruttore::class, 'istruttore_id');
    }

    /**
     * @return BelongsTo<Evento, $this>
     */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }
}
