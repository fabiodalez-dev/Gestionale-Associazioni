<?php

namespace App\Models;

use App\Contracts\AttivitaPagata;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Iscrizione di un socio a un corso (modalità ASD/SSD, issue #83): una per
 * corso e socio, in lista d'attesa oltre la capienza. La quota generata è
 * di categoria corso o centro estivo, mai associativa.
 */
class IscrizioneCorso extends Model implements AttivitaPagata
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const STATO_ATTIVA = 'attiva';

    public const STATO_SOSPESA = 'sospesa';

    public const STATO_RITIRATA = 'ritirata';

    public const STATO_LISTA_ATTESA = 'lista_attesa';

    /** Chiesta online, da valutare: non occupa un posto e non ha quote. */
    public const STATO_IN_APPROVAZIONE = 'in_approvazione';

    /** @var array<string, string> */
    public const STATI = [
        self::STATO_IN_APPROVAZIONE => 'Da approvare',
        self::STATO_ATTIVA => 'Attiva',
        self::STATO_SOSPESA => 'Sospesa',
        self::STATO_LISTA_ATTESA => "In lista d'attesa",
        self::STATO_RITIRATA => 'Ritirata',
    ];

    /** Stati che occupano un posto del corso. */
    public const STATI_OCCUPANO_POSTO = [self::STATO_ATTIVA, self::STATO_SOSPESA];

    protected $table = 'iscrizioni_corso';

    /** @var array<string, mixed> */
    protected $attributes = [
        'stato' => self::STATO_ATTIVA,
        'periodi' => 1,
    ];

    protected $fillable = [
        'associazione_id',
        'corso_id',
        'socio_id',
        'piano_id',
        'stato',
        'data_iscrizione',
        'data_inizio',
        'data_fine',
        'periodi',
        'quota_id',
        'genera_quota',
        'attivata_at',
        'quote_tolte_al_ritiro',
        'note',
        'online',
        'paga_entro',
    ];

    protected function casts(): array
    {
        return [
            'data_iscrizione' => 'date',
            'data_inizio' => 'date',
            'data_fine' => 'date',
            'periodi' => 'integer',
            'genera_quota' => 'boolean',
            'attivata_at' => 'datetime',
            'quote_tolte_al_ritiro' => 'array',
            'online' => 'boolean',
            'paga_entro' => 'datetime',
        ];
    }

    /** Il posto è suo: il termine per pagare non lo libera più, nemmeno se la banca restituisce l'addebito. */
    public function quotaPagata(): void
    {
        if ($this->paga_entro !== null) {
            $this->forceFill(['paga_entro' => null])->save();
        }
    }

    public function nomeAttivita(): ?string
    {
        return $this->stato === self::STATO_RITIRATA ? null : 'l\'iscrizione a '.($this->corso()->withoutGlobalScopes()->value('nome') ?? 'un corso');
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * Piano scelto all'iscrizione, anche se poi eliminato: resta nello
     * storico (il listino delle nuove iscrizioni esclude i piani eliminati).
     *
     * @return BelongsTo<PianoAbbonamento, $this>
     */
    public function piano(): BelongsTo
    {
        return $this->belongsTo(PianoAbbonamento::class, 'piano_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Quota, $this>
     */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class, 'quota_id');
    }

    /**
     * Tutte le quote dell'iscrizione: le rate del piano e la quota dei
     * servizi di un carnet (quota_id è la prima). In ordine di scadenza.
     *
     * @return MorphMany<Quota, $this>
     */
    public function quote(): MorphMany
    {
        return $this->morphMany(Quota::class, 'riferimento')->orderBy('data_scadenza')->orderBy('created_at');
    }

    /**
     * Servizi opzionali scelti all'iscrizione (fase 7).
     *
     * @return HasMany<IscrizioneCorsoServizio, $this>
     */
    public function servizi(): HasMany
    {
        return $this->hasMany(IscrizioneCorsoServizio::class, 'iscrizione_id')->orderBy('nome');
    }

    /**
     * Periodi del centro estivo scelti all'iscrizione, con date e prezzo
     * del momento.
     *
     * @return HasMany<IscrizioneCorsoPeriodo, $this>
     */
    public function periodiScelti(): HasMany
    {
        return $this->hasMany(IscrizioneCorsoPeriodo::class, 'iscrizione_id')->orderBy('data_inizio');
    }

    /**
     * Iscrizioni che occupano un posto (attive o sospese).
     *
     * @param  Builder<IscrizioneCorso>  $query
     * @return Builder<IscrizioneCorso>
     */
    public function scopeOccupanoPosto(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('stato'), self::STATI_OCCUPANO_POSTO);
    }

    /** Termine per pagare la prima quota, se è ancora da pagare. */
    public function daPagareEntro(): ?CarbonInterface
    {
        return $this->paga_entro !== null && $this->stato === self::STATO_ATTIVA && $this->quota !== null && ! $this->quota->isPagata()
            ? $this->paga_entro : null;
    }

    public function etichettaStato(): string
    {
        return self::STATI[$this->stato] ?? (string) $this->stato;
    }
}
