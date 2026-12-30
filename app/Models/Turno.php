<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Turno di volontariato (f.3 del piano "Organizzazione 3"): data, fascia
 * oraria e posti, con mansione richiesta e collegamenti opzionali a evento,
 * spazio e progetto (f.14). auto_conferma (f.4) conferma subito le
 * auto-candidature dei soci senza passare dall'approvazione admin.
 */
class Turno extends Model
{
    use NelPerimetroSedeTramite;

    /** Perimetro tramite l'evento; i turni senza evento sono di tutta l'associazione. */
    public const PERIMETRO_TRAMITE = 'evento';

    public const PERIMETRO_FACOLTATIVO = true;

    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    public const STATO_APERTO = 'aperto';

    public const STATO_CHIUSO = 'chiuso';

    public const STATI = [
        self::STATO_APERTO,
        self::STATO_CHIUSO,
    ];

    protected $table = 'turni';

    protected $fillable = [
        'associazione_id',
        'titolo',
        'data',
        'ora_inizio',
        'ora_fine',
        'posti',
        'mansione_id',
        'evento_id',
        'spazio_id',
        'progetto_id',
        'note',
        'stato',
        'auto_conferma',
        // Conferma da sola solo chi è già nel registro dei volontari (#422)
        'richiede_registro_volontari',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'posti' => 'integer',
            'auto_conferma' => 'boolean',
            'richiede_registro_volontari' => 'boolean',
        ];
    }

    public function isAperto(): bool
    {
        return $this->stato === self::STATO_APERTO;
    }

    /** Inizio con giorno e ora scritti nel turno, senza fuso. */
    public function inizio(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->data->toDateString().' '.$this->ora_inizio);
    }

    /** Gli orari dei turni sono italiani: si confrontano con l'ora italiana. */
    public function iniziato(): bool
    {
        return $this->inizio()->lte(CarbonImmutable::parse(now('Europe/Rome')->toDateTimeString()));
    }

    /** Stesso giorno e almeno un minuto in comune. */
    public function siSovrappone(self $altro): bool
    {
        $ora = fn (mixed $o): string => substr((string) $o, 0, 5);

        return $this->data->isSameDay($altro->data) && $ora($this->ora_inizio) < $ora($altro->ora_fine) && $ora($this->ora_fine) > $ora($altro->ora_inizio);
    }

    /**
     * Durata del turno in ore (per precompilare le ore effettive, f.5).
     */
    public function durataOre(): float
    {
        $inizio = Carbon::parse($this->ora_inizio);
        $fine = Carbon::parse($this->ora_fine);

        return round(abs($inizio->diffInHours($fine)), 2);
    }

    /**
     * Posti ancora liberi (escluse le assegnazioni rinunciate).
     */
    public function postiDisponibili(): int
    {
        $occupati = $this->assegnazioni()
            ->whereIn('stato', [TurnoAssegnazione::STATO_PROPOSTO, TurnoAssegnazione::STATO_CONFERMATO])
            ->count();

        return max(0, (int) $this->posti - $occupati);
    }

    /**
     * @param  Builder<Turno>  $query
     * @return Builder<Turno>
     */
    public function scopeAperti(Builder $query): Builder
    {
        return $query->where('stato', self::STATO_APERTO);
    }

    /**
     * @return BelongsTo<Mansione, $this>
     */
    public function mansione(): BelongsTo
    {
        return $this->belongsTo(Mansione::class, 'mansione_id');
    }

    /**
     * @return BelongsTo<Evento, $this>
     */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }

    /**
     * @return BelongsTo<Spazio, $this>
     */
    public function spazio(): BelongsTo
    {
        return $this->belongsTo(Spazio::class, 'spazio_id');
    }

    /**
     * @return BelongsTo<Progetto, $this>
     */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /**
     * @return HasMany<TurnoAssegnazione, $this>
     */
    public function assegnazioni(): HasMany
    {
        return $this->hasMany(TurnoAssegnazione::class, 'turno_id');
    }
}
