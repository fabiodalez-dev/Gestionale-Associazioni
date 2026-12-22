<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Raccolta pubblica di fondi occasionale (art. 87 comma 6 D.Lgs. 117/2017):
 * i movimenti di prima nota collegati e la relazione formano il rendiconto da
 * tenere con il bilancio.
 */
class RaccoltaFondi extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'raccolte_fondi';

    protected $fillable = [
        'associazione_id',
        'nome',
        'dal',
        'al',
        'luogo',
        'relazione',
        'depositata_il',
    ];

    protected function casts(): array
    {
        return [
            'dal' => 'date',
            'al' => 'date',
            'depositata_il' => 'date',
        ];
    }

    /**
     * @return HasMany<Movimento, $this>
     */
    public function movimenti(): HasMany
    {
        return $this->hasMany(Movimento::class, 'raccolta_id');
    }

    /** Deposito al RUNTS con il bilancio: 180 giorni dalla chiusura dell'esercizio solare. */
    public function depositoEntro(): Carbon
    {
        return Carbon::create($this->al->year, 12, 31)->startOfDay()->addDays(180);
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereNull('depositata_il')->get()
            ->filter(fn (self $r) => $r->depositoEntro()->betweenIncluded($dal, $al))
            ->map(fn (self $r) => [
                'titolo' => 'Deposito del rendiconto della raccolta fondi',
                'dettaglio' => $r->nome,
                'data' => $r->depositoEntro(),
                'url' => route('raccolte.show', $r),
            ])->values()->all();
    }
}
