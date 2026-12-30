<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HaCoordinate;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Services\VolontariTurni\RelazioneTurno;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Turno di volontariato (f.3 del piano "Organizzazione 3"): data, fascia
 * oraria e posti, con mansione richiesta e collegamenti opzionali a evento,
 * spazio e progetto (f.14). auto_conferma (f.4) conferma subito le
 * auto-candidature dei soci senza passare dall'approvazione admin.
 */
class Turno extends Model implements HasMedia
{
    use HaAllegati;
    use HaCoordinate;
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
        // Ritrovo di un turno sul territorio, e com'è andata
        'luogo',
        'latitudine',
        'longitudine',
        'esito_sopralluogo',
    ];

    /** @var list<string> Il testo può parlare di persone: nel registro attività non si copia */
    protected array $activityLogExcept = ['esito_sopralluogo'];

    /** Ciò che si vede su un calendario: se cambia, i calendari sostituiscono la voce. */
    private const CAMPI_CALENDARIO = ['titolo', 'data', 'ora_inizio', 'ora_fine', 'luogo', 'latitudine', 'longitudine', 'spazio_id', 'evento_id'];

    protected static function booted(): void
    {
        static::updating(function (self $turno): void {
            if ($turno->isDirty(self::CAMPI_CALENDARIO)) {
                $turno->revisione = (int) $turno->revisione + 1;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'posti' => 'integer',
            'auto_conferma' => 'boolean',
            'richiede_registro_volontari' => 'boolean',
            'latitudine' => 'decimal:6',
            'longitudine' => 'decimal:6',
            'revisione' => 'integer',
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

    /**
     * Dove ci si trova. Luogo e punto vengono sempre dalla stessa fonte: quello del
     * turno, altrimenti lo spazio, altrimenti l'evento.
     *
     * @return array{luogo: string|null, coordinate: string|null, mappa: string|null}|null
     */
    public function ritrovo(): ?array
    {
        return match (true) {
            filled($this->luogo) || $this->coordinate() !== null => ['luogo' => $this->luogo, 'coordinate' => $this->coordinate(), 'mappa' => $this->mappa()],
            $this->spazio !== null => ['luogo' => $this->spazio->nome, 'coordinate' => null, 'mappa' => null],
            // Di un evento in bozza o nel cestino il luogo non si dice ancora, o non si dice più
            $this->evento !== null && $this->evento->stato_pubblicazione !== Evento::STATO_BOZZA && $this->evento->deleted_at === null
                && (filled($this->evento->luogo) || $this->evento->coordinate() !== null) => ['luogo' => $this->evento->luogo, 'coordinate' => $this->evento->coordinate(), 'mappa' => $this->evento->mappa()],
            default => null,
        };
    }

    /**
     * I file della relazione di fine turno.
     *
     * @return MediaCollection<int, Media>
     */
    public function relazione(): MediaCollection
    {
        return $this->getMedia(self::COLLEZIONE_ALLEGATI);
    }

    /** @return HasMany<TurnoContributo, $this> */
    public function contributi(): HasMany
    {
        return $this->hasMany(TurnoContributo::class)->orderBy('created_at')->orderBy('id');
    }

    /** C'è già qualcosa da leggere su com'è andato. */
    public function haRelazione(): bool
    {
        return filled($this->esito_sopralluogo) || $this->relazione()->isNotEmpty() || $this->contributi->isNotEmpty();
    }

    /** I volontari possono ancora raccontare com'è andata: dal giorno del turno, per una settimana. */
    public function relazioneAperta(): bool
    {
        $oggi = now('Europe/Rome')->toDateString();

        return $this->data->toDateString() <= $oggi && $this->data->copy()->addDays(RelazioneTurno::GIORNI)->toDateString() >= $oggi;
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
