<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Raccolta pubblica di fondi occasionale (art. 87 comma 6 D.Lgs. 117/2017):
 * i movimenti di prima nota collegati e la relazione formano il rendiconto da
 * tenere con il bilancio. Può avere una pagina sul sito con l'obiettivo e la
 * donazione diretta.
 */
class RaccoltaFondi extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati {
        registerMediaCollections as private registraAllegati;
    }
    use HasDefaultActivityLog;
    use HasUuids;

    public const COLLEZIONE_FOTO = 'foto';

    protected $table = 'raccolte_fondi';

    protected $attributes = ['pubblica' => false];

    protected $fillable = [
        'associazione_id',
        'nome',
        'dal',
        'al',
        'luogo',
        'relazione',
        'depositata_il',
        'pubblica',
        'testo',
        'obiettivo',
    ];

    protected function casts(): array
    {
        return [
            'dal' => 'date',
            'al' => 'date',
            'depositata_il' => 'date',
            'pubblica' => 'boolean',
            'obiettivo' => 'decimal:2',
            'telegram_inviato_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->registraAllegati();
        $this->addMediaCollection(self::COLLEZIONE_FOTO)->useDisk('media_private')->singleFile();
    }

    /**
     * @return HasMany<Movimento, $this>
     */
    public function movimenti(): HasMany
    {
        return $this->hasMany(Movimento::class, 'raccolta_id');
    }

    /** Si può donare dal sito: ha la pagina ed è nel suo periodo. */
    public function aperta(): bool
    {
        $oggi = OraItaliana::adesso()->toDateString();

        return $this->pubblica && $this->dal->toDateString() <= $oggi && $this->al->toDateString() >= $oggi;
    }

    /**
     * Le raccolte a cui si può donare adesso dal sito.
     *
     * @param  Builder<RaccoltaFondi>  $query
     * @return Builder<RaccoltaFondi>
     */
    public function scopeAperte(Builder $query): Builder
    {
        $oggi = OraItaliana::adesso()->toDateString();

        return $query->where('pubblica', true)->whereDate('dal', '<=', $oggi)->whereDate('al', '>=', $oggi);
    }

    /**
     * Quanto è stato raccolto: le entrate del rendiconto, dal sito e a mano,
     * senza le donazioni restituite. Le spese non lo riducono.
     */
    public function raccolto(): float
    {
        $restituite = Donazione::allTenants()->where('associazione_id', $this->associazione_id)->whereNotNull('rimborsata_il')->select('id');

        // Il totale è lo stesso per tutti: anche per chi vede una sola sede o lavora in un'altra associazione
        return round((float) $this->movimenti()->withoutGlobalScopes(['sede', 'associazione'])->where('associazione_id', $this->associazione_id)->where('tipo', Movimento::TIPO_ENTRATA)
            ->where(fn (Builder $q) => $q->whereNull('origine_type')
                ->orWhere('origine_type', '!=', (new Donazione)->getMorphClass())
                ->orWhereNotIn('origine_id', $restituite))
            ->sum('importo'), 2);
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
