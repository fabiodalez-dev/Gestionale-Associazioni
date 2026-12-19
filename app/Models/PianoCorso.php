<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Piano tariffario di un corso (#111): mensile, trimestrale o stagionale con
 * l'importo di ogni periodo, oppure rateizzato con le rate (importo e
 * scadenza). Cambiare un piano vale per le iscrizioni successive: le quote
 * già generate restano come sono.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $corso_id
 * @property string $tipo
 * @property string|null $nome
 * @property string|null $importo
 * @property list<array{importo: string, scadenza: string}>|null $rate
 * @property bool $attivo
 * @property-read Corso $corso
 */
class PianoCorso extends Model
{
    use BelongsToAssociazione;
    use HasFactory;
    use HasUuids;

    public const TIPO_MENSILE = 'mensile';

    public const TIPO_TRIMESTRALE = 'trimestrale';

    public const TIPO_STAGIONALE = 'stagionale';

    public const TIPO_RATEIZZATO = 'rateizzato';

    public const TIPI = [
        self::TIPO_MENSILE => 'Mensile',
        self::TIPO_TRIMESTRALE => 'Trimestrale',
        self::TIPO_STAGIONALE => 'Stagionale',
        self::TIPO_RATEIZZATO => 'Rateizzato',
    ];

    /** Massimo numero di rate di un piano rateizzato. */
    public const MAX_RATE = 12;

    protected $table = 'corsi_piani';

    protected $fillable = [
        'associazione_id',
        'corso_id',
        'tipo',
        'nome',
        'importo',
        'rate',
        'attivo',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
            'rate' => 'array',
            'attivo' => 'boolean',
        ];
    }

    /**
     * Nome del piano da mostrare: quello scelto con il tipo, o il solo tipo
     * ("Ridotto (Mensile)", "Rateizzato").
     */
    public function etichetta(): string
    {
        $tipo = self::TIPI[$this->tipo] ?? $this->tipo;

        return filled($this->nome) ? "{$this->nome} ({$tipo})" : $tipo;
    }

    /**
     * Prezzo in breve: "40,00 € al mese", "300,00 € in 3 rate".
     *
     * @api usato nelle viste dei corsi
     */
    public function prezzo(): string
    {
        $euro = fn (float $valore) => number_format($valore, 2, ',', '.').' €';

        return match ($this->tipo) {
            self::TIPO_MENSILE => $euro((float) $this->importo).' al mese',
            self::TIPO_TRIMESTRALE => $euro((float) $this->importo).' a trimestre',
            self::TIPO_STAGIONALE => $euro((float) $this->importo).' per la stagione',
            default => $euro($this->totaleRate()).' in '.count($this->rate ?? []).' '.(count($this->rate ?? []) === 1 ? 'rata' : 'rate'),
        };
    }

    public function totaleRate(): float
    {
        return round(array_sum(array_map(fn (array $rata) => (float) $rata['importo'], $this->rate ?? [])), 2);
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }

    /**
     * @return HasMany<IscrizioneCorso, $this>
     */
    public function iscrizioni(): HasMany
    {
        return $this->hasMany(IscrizioneCorso::class, 'piano_id');
    }
}
