<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Piano di abbonamento (modalità ASD/SSD, issue #83): a periodo (durata in
 * mesi o in giorni, es. la settimana di un centro estivo) o carnet di
 * ingressi con validità facoltativa. Senza corso vale per tutti i corsi e,
 * per i carnet, anche per gli ingressi in sede.
 */
class PianoAbbonamento extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use SoftDeletes;

    public const TIPO_PERIODO = 'periodo';

    public const TIPO_CARNET = 'carnet';

    /** @var array<string, string> */
    public const TIPI = [
        self::TIPO_PERIODO => 'Abbonamento a periodo',
        self::TIPO_CARNET => 'Carnet di ingressi',
    ];

    protected $table = 'piani_abbonamento';

    /** @var array<string, mixed> */
    protected $attributes = [
        'attivo' => true,
    ];

    protected $fillable = [
        'associazione_id',
        'corso_id',
        'nome',
        'tipo',
        'durata_mesi',
        'ingressi',
        'validita_giorni',
        'prezzo',
        // Natura fiscale (fase 6); vuota = quella del corso, o istituzionale
        'natura',
        'attivo',
    ];

    protected function casts(): array
    {
        return [
            'durata_mesi' => 'integer',
            'ingressi' => 'integer',
            'validita_giorni' => 'integer',
            'prezzo' => 'decimal:2',
            'attivo' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }

    public function isCarnet(): bool
    {
        return $this->tipo === self::TIPO_CARNET;
    }

    /**
     * Ultimo giorno coperto da $periodi periodi a partire da $inizio (piani
     * a periodo); null se il piano non ha durata.
     */
    public function fineDa(CarbonInterface $inizio, int $periodi = 1): ?CarbonInterface
    {
        $periodi = max(1, $periodi);

        if ($this->durata_mesi !== null && $this->durata_mesi > 0) {
            return $inizio->copy()->addMonthsNoOverflow($this->durata_mesi * $periodi)->subDay();
        }

        if ($this->validita_giorni !== null && $this->validita_giorni > 0) {
            return $inizio->copy()->addDays($this->validita_giorni * $periodi - 1);
        }

        return null;
    }

    /** Descrizione breve: "10 ingressi, validi 90 giorni", "3 mesi", "7 giorni". */
    public function descrizioneDurata(): string
    {
        if ($this->isCarnet()) {
            $ingressi = (int) $this->ingressi;
            $testo = $ingressi === 1 ? '1 ingresso' : "{$ingressi} ingressi";

            return $this->validita_giorni !== null ? "{$testo}, validi {$this->validita_giorni} giorni" : $testo;
        }

        if ($this->durata_mesi !== null) {
            return $this->durata_mesi === 1 ? '1 mese' : "{$this->durata_mesi} mesi";
        }

        if ($this->validita_giorni !== null) {
            return $this->validita_giorni === 7 ? '1 settimana' : "{$this->validita_giorni} giorni";
        }

        return 'Senza scadenza';
    }

    public function etichetta(): string
    {
        return $this->nome.' · '.$this->descrizioneDurata().' · € '.number_format((float) $this->prezzo, 2, ',', '.');
    }
}
