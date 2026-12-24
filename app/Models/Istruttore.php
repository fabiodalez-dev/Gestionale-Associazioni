<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Istruttore o allenatore (modalità ASD/SSD, issue #83, fase 4). Può essere
 * un socio (socio_id) o un esterno. Il compenso è orario, fisso a lezione,
 * in percentuale sugli incassi dei suoi corsi o nessuno (volontario); i
 * corsi assegnati (corso_istruttore) possono avere tariffa e percentuale
 * proprie. tariffa_oraria vale per ora con il compenso orario e per
 * lezione con il compenso fisso a lezione.
 */
class Istruttore extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use SoftDeletes;

    public const COMPENSO_ORARIO = 'orario';

    public const COMPENSO_PERCENTUALE = 'percentuale';

    public const COMPENSO_FISSO_LEZIONE = 'fisso_lezione';

    public const COMPENSO_NESSUNO = 'nessuno';

    /** @var array<string, string> */
    public const TIPI_COMPENSO = [
        self::COMPENSO_ORARIO => 'A ore',
        self::COMPENSO_FISSO_LEZIONE => 'Fisso a lezione',
        self::COMPENSO_PERCENTUALE => 'Percentuale sugli incassi dei corsi',
        self::COMPENSO_NESSUNO => 'Nessun compenso',
    ];

    /**
     * Inquadramento dichiarato dall'associazione: il gestionale non ne
     * ricava obblighi fiscali o contributivi.
     *
     * @var array<string, string>
     */
    public const TIPI_RAPPORTO = [
        'collaborazione' => 'Collaborazione coordinata e continuativa',
        'autonomo' => 'Lavoro autonomo (partita IVA)',
        'occasionale' => 'Prestazione occasionale',
        'subordinato' => 'Lavoro subordinato',
        'volontario' => 'Volontario (solo rimborsi spese)',
        'altro' => 'Altro',
    ];

    protected $table = 'istruttori';

    /** @var array<string, mixed> */
    protected $attributes = [
        'tipo_rapporto' => 'collaborazione',
        'tipo_compenso' => self::COMPENSO_ORARIO,
        'attivo' => true,
    ];

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'nome',
        'cognome',
        'codice_fiscale',
        'email',
        'telefono',
        'qualifica',
        'tipo_rapporto',
        'tipo_compenso',
        'tariffa_oraria',
        'percentuale',
        'attivo',
        'note',
    ];

    protected static function booted(): void
    {
        // L'autorizzazione vale per la persona: con un altro socio collegato va ridata
        static::updating(function (self $istruttore): void {
            if ($istruttore->isDirty('socio_id')) {
                $istruttore->vede_schede_minori = false;
            }
        });
        // Resta nel registro anche quando l'autorizzazione cade da sola
        static::updated(function (self $istruttore): void {
            if ($istruttore->wasChanged('vede_schede_minori')) {
                /** @var Utente|null $chi */
                $chi = auth('web')->user();
                activity()->performedOn($istruttore)->causedBy($chi)->withProperties(['associazione_id' => $istruttore->associazione_id])
                    ->log($istruttore->vede_schede_minori ? 'Istruttore autorizzato alle schede dei minori' : 'Autorizzazione alle schede dei minori tolta');
            }
        });
        // Chi diventa socio porta con sé le sue abilitazioni
        static::saved(function (self $istruttore): void {
            if ($istruttore->socio_id !== null && ($istruttore->wasChanged('socio_id') || $istruttore->wasRecentlyCreated)) {
                Abilitazione::query()->withoutGlobalScopes()->where('istruttore_id', $istruttore->id)->toBase()
                    ->update(['socio_id' => $istruttore->socio_id, 'istruttore_id' => null]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'tariffa_oraria' => 'decimal:2',
            'percentuale' => 'decimal:2',
            'attivo' => 'boolean',
            'vede_schede_minori' => 'boolean',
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
     * Corsi assegnati, con tariffa e percentuale proprie del corso.
     *
     * @return HasMany<CorsoIstruttore, $this>
     */
    public function assegnazioni(): HasMany
    {
        return $this->hasMany(CorsoIstruttore::class, 'istruttore_id');
    }

    /**
     * @return HasMany<OraIstruttore, $this>
     */
    public function ore(): HasMany
    {
        return $this->hasMany(OraIstruttore::class, 'istruttore_id');
    }

    /**
     * @return HasMany<CompensoIstruttore, $this>
     */
    public function compensi(): HasMany
    {
        return $this->hasMany(CompensoIstruttore::class, 'istruttore_id');
    }

    /**
     * @return HasMany<PropostaOre, $this>
     */
    public function proposteOre(): HasMany
    {
        return $this->hasMany(PropostaOre::class, 'istruttore_id');
    }

    /**
     * @param  Builder<Istruttore>  $query
     * @return Builder<Istruttore>
     */
    public function scopeAttivi(Builder $query): Builder
    {
        return $query->where('attivo', true);
    }

    public function getNomeCompletoAttribute(): string
    {
        return trim($this->cognome.' '.$this->nome);
    }

    public function etichettaCompenso(): string
    {
        return self::TIPI_COMPENSO[$this->tipo_compenso] ?? (string) $this->tipo_compenso;
    }

    public function etichettaRapporto(): string
    {
        return self::TIPI_RAPPORTO[$this->tipo_rapporto] ?? (string) $this->tipo_rapporto;
    }

    /** Descrizione breve della tariffa, es. "€ 20,00/ora" o "10%". */
    public function descrizioneTariffa(): string
    {
        $euro = fn (mixed $v) => '€ '.number_format((float) $v, 2, ',', '.');

        return match ($this->tipo_compenso) {
            self::COMPENSO_ORARIO => $this->tariffa_oraria !== null ? $euro($this->tariffa_oraria).'/ora' : 'tariffa da indicare',
            self::COMPENSO_FISSO_LEZIONE => $this->tariffa_oraria !== null ? $euro($this->tariffa_oraria).' a lezione' : 'tariffa da indicare',
            self::COMPENSO_PERCENTUALE => $this->percentuale !== null ? rtrim(rtrim(number_format((float) $this->percentuale, 2, ',', ''), '0'), ',').'%' : 'percentuale da indicare',
            default => 'nessun compenso',
        };
    }
}
