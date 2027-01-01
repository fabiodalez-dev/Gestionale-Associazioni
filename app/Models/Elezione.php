<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Elezione di un organo sociale in assemblea (issue #9). Ciclo di vita:
 * candidature → voto → scrutinio → proclamata. Con la regola di parità
 * "ballottaggio" una parità sull'ultimo posto porta lo scrutinio in
 * "ballottaggio": si riapre il voto (turno 2) tra i soli candidati a pari
 * preferenze per i posti rimasti. Alla proclamazione le cariche attive dei
 * ruoli dell'organo si chiudono e gli eletti ricevono la carica dell'organo
 * per la durata del mandato.
 */
class Elezione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const STATO_CANDIDATURE = 'candidature';

    public const STATO_VOTO = 'voto';

    public const STATO_SCRUTINIO = 'scrutinio';

    public const STATO_BALLOTTAGGIO = 'ballottaggio';

    public const STATO_PROCLAMATA = 'proclamata';

    public const STATI = [
        self::STATO_CANDIDATURE => 'Candidature',
        self::STATO_VOTO => 'Voto aperto',
        self::STATO_SCRUTINIO => 'Scrutinio',
        self::STATO_BALLOTTAGGIO => 'In attesa di ballottaggio',
        self::STATO_PROCLAMATA => 'Proclamata',
    ];

    /**
     * Organi eleggibili: etichetta, ruolo dato agli eletti e ruoli delle
     * cariche uscenti (chiuse alla proclamazione).
     */
    public const ORGANI = [
        'direttivo' => [
            'label' => 'Consiglio direttivo',
            'ruolo' => 'Consigliere',
            'uscenti' => ['Presidente', 'Vicepresidente', 'Segretario', 'Tesoriere', 'Consigliere'],
        ],
        'revisori' => [
            'label' => 'Organo di controllo / revisori dei conti',
            'ruolo' => 'Revisore dei Conti',
            'uscenti' => ['Revisore dei Conti'],
        ],
        'probiviri' => [
            'label' => 'Collegio dei probiviri',
            'ruolo' => 'Probiviro',
            'uscenti' => ['Probiviro'],
        ],
    ];

    /** Come si risolvono le parità di preferenze. */
    public const REGOLE_PARITA = [
        'anzianita_iscrizione' => 'Prevale chi è iscritto da più tempo',
        'eta' => 'Prevale il più anziano d\'età',
        'ballottaggio' => 'Ballottaggio tra i candidati a pari preferenze sull\'ultimo posto (poi prevale chi è iscritto da più tempo)',
    ];

    protected $table = 'elezioni';

    /** Stessi default delle colonne, già disponibili sul modello appena creato. */
    protected $attributes = [
        'stato' => self::STATO_CANDIDATURE,
        'turno' => 1,
        'regola_parita' => 'anzianita_iscrizione',
        'durata_mandato_mesi' => 36,
        'anzianita_minima_mesi' => 0,
        'schede_valide_sala' => 0,
        'schede_bianche_sala' => 0,
        'schede_nulle_sala' => 0,
        'ballottaggio_schede_valide_sala' => 0,
        'ballottaggio_schede_bianche_sala' => 0,
        'ballottaggio_schede_nulle_sala' => 0,
    ];

    protected $fillable = [
        'associazione_id',
        'riunione_id',
        'organo',
        'posti',
        'max_preferenze',
        'durata_mandato_mesi',
        'candidature_dal',
        'candidature_al',
        'anzianita_minima_mesi',
        'regola_parita',
        'stato',
        'turno',
        'posti_ballottaggio',
        'voto_aperto_at',
        'voto_chiuso_at',
        'schede_valide_sala',
        'schede_bianche_sala',
        'schede_nulle_sala',
        'ballottaggio_schede_valide_sala',
        'ballottaggio_schede_bianche_sala',
        'ballottaggio_schede_nulle_sala',
        'proclamata_at',
    ];

    protected function casts(): array
    {
        return [
            'posti' => 'integer',
            'max_preferenze' => 'integer',
            'durata_mandato_mesi' => 'integer',
            'candidature_dal' => 'date',
            'candidature_al' => 'date',
            'anzianita_minima_mesi' => 'integer',
            'voto_aperto_at' => 'datetime',
            'voto_chiuso_at' => 'datetime',
            'schede_valide_sala' => 'integer',
            'schede_bianche_sala' => 'integer',
            'schede_nulle_sala' => 'integer',
            'turno' => 'integer',
            'posti_ballottaggio' => 'integer',
            'ballottaggio_schede_valide_sala' => 'integer',
            'ballottaggio_schede_bianche_sala' => 'integer',
            'ballottaggio_schede_nulle_sala' => 'integer',
            'proclamata_at' => 'datetime',
            'cariche_confermate_at' => 'datetime',
            'candidature_avvisate_at' => 'datetime',
            'risultato_avvisato_at' => 'datetime',
        ];
    }

    public function statoLabel(): string
    {
        return self::STATI[$this->stato] ?? $this->stato;
    }

    public function organoLabel(): string
    {
        return self::ORGANI[$this->organo]['label'] ?? $this->organo;
    }

    public function ruoloEletti(): string
    {
        return self::ORGANI[$this->organo]['ruolo'] ?? 'Consigliere';
    }

    /**
     * @return list<string>
     */
    public function ruoliUscenti(): array
    {
        return self::ORGANI[$this->organo]['uscenti'] ?? [];
    }

    /** Si vota (o si è votato) al ballottaggio? */
    public function isBallottaggio(): bool
    {
        return $this->turno > 1;
    }

    /**
     * Preferenze per scheda nel turno corrente: al ballottaggio non più dei
     * posti rimasti da assegnare.
     */
    public function maxPreferenzeTurno(): int
    {
        return $this->isBallottaggio()
            ? max(1, min($this->max_preferenze, (int) $this->posti_ballottaggio))
            : $this->max_preferenze;
    }

    /** Le candidature si presentano dall'area soci in questo momento? */
    public function candidatureAperte(): bool
    {
        $oggi = OraItaliana::giorno();

        return $this->stato === self::STATO_CANDIDATURE
            && ! $this->candidature_dal->isAfter($oggi)
            && ! $this->candidature_al->isBefore($oggi);
    }

    /**
     * @return BelongsTo<Riunione, $this>
     */
    public function riunione(): BelongsTo
    {
        return $this->belongsTo(Riunione::class, 'riunione_id');
    }

    /**
     * @return HasMany<Candidatura, $this>
     */
    public function candidature(): HasMany
    {
        return $this->hasMany(Candidatura::class, 'elezione_id');
    }

    /**
     * @return HasMany<SchedaElezione, $this>
     */
    public function schede(): HasMany
    {
        return $this->hasMany(SchedaElezione::class, 'elezione_id');
    }

    /**
     * @return HasMany<VotanteElezione, $this>
     */
    public function votanti(): HasMany
    {
        return $this->hasMany(VotanteElezione::class, 'elezione_id');
    }
}
