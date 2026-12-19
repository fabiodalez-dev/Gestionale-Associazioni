<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Corso sportivo (#111, parte della #83): una disciplina in una stagione
 * sportiva, con il periodo delle lezioni, un istruttore facoltativo,
 * l'eventuale serie di eventi ricorrenti delle lezioni e un numero di posti
 * (null = senza limite). Ha uno o più piani tariffari; iscrivere un socio
 * con un piano genera le sue quote.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $nome
 * @property string $disciplina
 * @property string $stagione
 * @property Carbon $data_inizio
 * @property Carbon $data_fine
 * @property string|null $istruttore_id
 * @property string|null $serie_id
 * @property int|null $posti_massimi
 * @property string|null $descrizione
 * @property bool $attivo
 * @property-read Istruttore|null $istruttore
 */
class Corso extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    protected $table = 'corsi';

    protected $fillable = [
        'associazione_id',
        'nome',
        'disciplina',
        'stagione',
        'data_inizio',
        'data_fine',
        'istruttore_id',
        'serie_id',
        'posti_massimi',
        'descrizione',
        'attivo',
    ];

    protected function casts(): array
    {
        return [
            'data_inizio' => 'date',
            'data_fine' => 'date',
            'posti_massimi' => 'integer',
            'attivo' => 'boolean',
        ];
    }

    /**
     * Anno di tesseramento della stagione ("2026/2027" → 2026): è l'anno
     * delle quote generate dalle iscrizioni.
     */
    public function annoStagione(): int
    {
        return (int) substr($this->stagione, 0, 4);
    }

    /**
     * @return BelongsTo<Istruttore, $this>
     */
    public function istruttore(): BelongsTo
    {
        return $this->belongsTo(Istruttore::class, 'istruttore_id');
    }

    /**
     * @return HasMany<PianoCorso, $this>
     */
    public function piani(): HasMany
    {
        return $this->hasMany(PianoCorso::class, 'corso_id');
    }

    /**
     * @return HasMany<IscrizioneCorso, $this>
     */
    public function iscrizioni(): HasMany
    {
        return $this->hasMany(IscrizioneCorso::class, 'corso_id');
    }

    /**
     * Iscrizioni non ritirate di tutta l'associazione, anche fuori dal
     * perimetro di sede dell'operatore: sono quelle che occupano i posti.
     *
     * @return HasMany<IscrizioneCorso, $this>
     */
    public function iscrizioniAttive(): HasMany
    {
        return $this->iscrizioni()->withoutGlobalScope('sede')->whereNull('data_ritiro');
    }
}
