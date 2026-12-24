<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Settings\AsdSettings;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Regola di riduzione o codice sconto. Il calcolo sta tutto in CalcoloQuota. */
class RiduzioneQuota extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const NUCLEO = 'nucleo';

    public const ETA = 'eta';

    public const INGRESSO = 'ingresso';

    public const CODICE = 'codice';

    public const TIPI = [
        self::NUCLEO => 'Familiari',
        self::ETA => 'Età',
        self::INGRESSO => 'Iscrizione ad anno iniziato',
        self::CODICE => 'Codice sconto',
    ];

    public const AMBITI = ['associativa' => 'Quota associativa', 'corso' => 'Corsi e centri estivi', 'tutte' => 'Tutte e due'];

    protected $table = 'riduzioni_quota';

    protected $attributes = ['ambito' => 'associativa', 'cumulabile' => false, 'attiva' => true, 'parametri' => '[]'];

    protected $fillable = ['associazione_id', 'nome', 'tipo', 'ambito', 'parametri', 'percentuale', 'importo', 'cumulabile', 'codice', 'usi_massimi', 'dal', 'al', 'attiva'];

    protected function casts(): array
    {
        return [
            'parametri' => 'array',
            'percentuale' => 'decimal:2',
            'importo' => 'decimal:2',
            'cumulabile' => 'boolean',
            'usi_massimi' => 'integer',
            'dal' => 'date',
            'al' => 'date',
            'attiva' => 'boolean',
        ];
    }

    /** @return HasMany<Quota, $this> */
    public function quote(): HasMany
    {
        return $this->hasMany(Quota::class, 'riduzione_id');
    }

    public function valeOggi(): bool
    {
        $oggi = now('Europe/Rome')->toDateString();

        return $this->attiva && ($this->dal === null || $this->dal->toDateString() <= $oggi) && ($this->al === null || $this->al->toDateString() >= $oggi);
    }

    public function valePer(string $categoria): bool
    {
        return match ($categoria) {
            Quota::CATEGORIA_ASSOCIATIVA => $this->ambito !== 'corso',
            Quota::CATEGORIA_CORSO, Quota::CATEGORIA_CENTRO_ESTIVO => $this->ambito !== 'associativa',
            default => false,
        };
    }

    /** Riduzione in centesimi su un importo pieno in centesimi. */
    public function centesimi(int $pieno): int
    {
        return $this->percentuale !== null ? (int) round($pieno * (float) $this->percentuale / 100) : (int) round((float) $this->importo * 100);
    }

    public function valore(): string
    {
        return $this->percentuale !== null
            ? rtrim(rtrim(number_format((float) $this->percentuale, 2, ',', ''), '0'), ',').'%'
            : number_format((float) $this->importo, 2, ',', '.').' €';
    }

    /**
     * La condizione in parole.
     *
     * @api chiamato dalla vista
     */
    public function condizione(): string
    {
        $p = $this->parametri;

        return match ($this->tipo) {
            self::NUCLEO => 'dal '.($p['dal_membro'] ?? 2).'° familiare dello stesso nucleo',
            self::ETA => trim((isset($p['eta_min']) ? 'da '.$p['eta_min'].' anni ' : '').(isset($p['eta_max']) ? 'fino a '.$p['eta_max'].' anni' : '')),
            self::INGRESSO => 'per chi si iscrive da '.(AsdSettings::MESI[$p['dal_mese'] ?? 1] ?? '').' in poi',
            default => 'codice '.$this->codice.($this->usi_massimi !== null ? ", al massimo {$this->usi_massimi} volte" : ''),
        };
    }
}
