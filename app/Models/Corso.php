<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use App\Settings\AsdFiscoSettings;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Corso o centro estivo (modalità ASD/SSD, issue #83). Le lezioni sono
 * eventi con corso_id, generati da CorsiService; le iscrizioni dei soci
 * stanno in iscrizioni_corso, i prezzi nei piani di abbonamento.
 * `stagione` è l'anno in cui comincia (vedi AnnoSociale).
 */
class Corso extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSede;
    use SoftDeletes;

    /** Sede vuota = di tutta l'associazione, visibile anche agli utenti limitati a una sede. */
    public const SEDE_FACOLTATIVA = true;

    public const TIPO_CORSO = 'corso';

    public const TIPO_CENTRO_ESTIVO = 'centro_estivo';

    /** @var array<string, string> */
    public const TIPI = [
        self::TIPO_CORSO => 'Corso',
        self::TIPO_CENTRO_ESTIVO => 'Centro estivo',
    ];

    public const STATO_BOZZA = 'bozza';

    public const STATO_ATTIVO = 'attivo';

    public const STATO_ARCHIVIATO = 'archiviato';

    /** @var array<string, string> */
    public const STATI = [
        self::STATO_BOZZA => 'Bozza',
        self::STATO_ATTIVO => 'Attivo',
        self::STATO_ARCHIVIATO => 'Archiviato',
    ];

    public const CERTIFICATO_NESSUNO = 'nessuno';

    /** @var array<string, string> */
    public const CERTIFICATI = [
        self::CERTIFICATO_NESSUNO => 'Nessuno',
        'non_agonistico' => 'Non agonistico',
        'agonistico' => 'Agonistico',
    ];

    protected $table = 'corsi';

    /** @var array<string, mixed> */
    protected $attributes = [
        'tipo' => self::TIPO_CORSO,
        'stato' => self::STATO_BOZZA,
        'certificato_richiesto' => self::CERTIFICATO_NESSUNO,
        'natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE,
        'sul_sito' => false,
        'iscrizioni_online' => false,
        // Finché non si sceglie altro, le richieste online le valuta la segreteria
        'iscrizioni_approvazione' => true,
    ];

    protected $fillable = [
        'associazione_id',
        'sede_id',
        'nome',
        'descrizione',
        'tipo',
        'disciplina',
        'stagione',
        'data_inizio',
        'data_fine',
        'capienza',
        'eta_min',
        'eta_max',
        'certificato_richiesto',
        // Natura fiscale delle quote del corso (fase 6): istituzionale o commerciale
        'natura',
        'stato',
        'sul_sito',
        'iscrizioni_online',
        'iscrizioni_dal',
        'iscrizioni_al',
        'iscrizioni_approvazione',
        'iscrizioni_giorni_pagamento',
        // Modello dell'attestato di partecipazione
        'attestato',
    ];

    protected function casts(): array
    {
        return [
            'stagione' => 'integer',
            'data_inizio' => 'date',
            'data_fine' => 'date',
            'capienza' => 'integer',
            'eta_min' => 'integer',
            'eta_max' => 'integer',
            'sul_sito' => 'boolean',
            'iscrizioni_online' => 'boolean',
            'iscrizioni_dal' => 'date',
            'iscrizioni_al' => 'date',
            'iscrizioni_approvazione' => 'boolean',
            'iscrizioni_giorni_pagamento' => 'integer',
            'attestato' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Sede, $this>
     */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /**
     * Lezioni del corso.
     *
     * @return HasMany<Evento, $this>
     */
    public function lezioni(): HasMany
    {
        return $this->hasMany(Evento::class, 'corso_id');
    }

    /**
     * @return HasMany<IscrizioneCorso, $this>
     */
    public function iscrizioni(): HasMany
    {
        return $this->hasMany(IscrizioneCorso::class, 'corso_id');
    }

    /**
     * @return HasMany<PianoAbbonamento, $this>
     */
    public function piani(): HasMany
    {
        return $this->hasMany(PianoAbbonamento::class, 'corso_id');
    }

    /**
     * Servizi opzionali (mensa, pre/post orario, trasporto…), fase 7.
     *
     * @return HasMany<ServizioCorso, $this>
     */
    public function servizi(): HasMany
    {
        return $this->hasMany(ServizioCorso::class, 'corso_id')->orderBy('nome');
    }

    /**
     * Periodi datati di un centro estivo (settimane o turni, anche non
     * contigui), in ordine di data.
     *
     * @return HasMany<PeriodoCorso, $this>
     */
    public function periodi(): HasMany
    {
        return $this->hasMany(PeriodoCorso::class, 'corso_id')->orderBy('data_inizio')->orderBy('nome');
    }

    /**
     * Istruttori assegnati al corso (modalità ASD/SSD, fase 4).
     *
     * @return HasMany<CorsoIstruttore, $this>
     */
    public function assegnazioniIstruttori(): HasMany
    {
        return $this->hasMany(CorsoIstruttore::class, 'corso_id');
    }

    public function isCentroEstivo(): bool
    {
        return $this->tipo === self::TIPO_CENTRO_ESTIVO;
    }

    /** Categoria delle quote generate dalle iscrizioni al corso. */
    public function categoriaQuota(): string
    {
        return $this->isCentroEstivo() ? Quota::CATEGORIA_CENTRO_ESTIVO : Quota::CATEGORIA_CORSO;
    }

    public function etichettaTipo(): string
    {
        return self::TIPI[$this->tipo] ?? (string) $this->tipo;
    }

    public function etichettaStato(): string
    {
        return self::STATI[$this->stato] ?? (string) $this->stato;
    }

    /**
     * Abilitazioni richieste all'istruttore.
     *
     * @return BelongsToMany<TipoAbilitazione, $this>
     */
    public function requisiti(): BelongsToMany
    {
        return $this->belongsToMany(TipoAbilitazione::class, 'corso_requisiti', 'corso_id', 'tipo_id');
    }
}
