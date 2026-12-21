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

    /**
     * Fatturazione a cadenza (piani a periodo): una quota per ogni mese o
     * trimestre del corso, dal periodo in cui comincia l'iscrizione alla
     * fine del corso; il prezzo è quello di un mese o di un trimestre.
     * Vuota = quota per i periodi scelti all'iscrizione (anche stagionale).
     */
    public const FATTURAZIONE_MENSILE = 'mensile';

    public const FATTURAZIONE_TRIMESTRALE = 'trimestrale';

    /** @var array<string, string> */
    public const FATTURAZIONI = [
        self::FATTURAZIONE_MENSILE => 'Una quota al mese',
        self::FATTURAZIONE_TRIMESTRALE => 'Una quota a trimestre',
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
        // Rate (fase 7): vuoto o 1 = rata unica
        'rate',
        'rate_ogni_mesi',
        // Fatturazione a cadenza: mensile o trimestrale sulla durata del corso
        'fatturazione',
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
            'rate' => 'integer',
            'rate_ogni_mesi' => 'integer',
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

    /** Piano a periodo con una quota al mese o al trimestre del corso. */
    public function aCadenza(): bool
    {
        return ! $this->isCarnet() && array_key_exists((string) $this->fatturazione, self::FATTURAZIONI);
    }

    /** Mesi coperti da ogni quota di un piano a cadenza (1 o 3). */
    public function mesiCadenza(): int
    {
        return $this->fatturazione === self::FATTURAZIONE_TRIMESTRALE ? 3 : 1;
    }

    /** Numero di rate della quota: 1 per i carnet, i piani a cadenza e quelli senza rate. */
    public function numeroRate(): int
    {
        return ! $this->isCarnet() && ! $this->aCadenza() && $this->rate !== null && $this->rate > 1 ? $this->rate : 1;
    }

    /** Mesi tra una rata e la successiva (1 se non indicato). */
    public function mesiTraRate(): int
    {
        return $this->rate_ogni_mesi !== null && $this->rate_ogni_mesi > 0 ? $this->rate_ogni_mesi : 1;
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

        if ($this->aCadenza()) {
            return $this->mesiCadenza() === 1 ? 'al mese, per la durata del corso' : 'a trimestre, per la durata del corso';
        }

        if ($this->durata_mesi !== null) {
            return $this->durata_mesi === 1 ? '1 mese' : "{$this->durata_mesi} mesi";
        }

        if ($this->validita_giorni !== null) {
            return $this->validita_giorni === 7 ? '1 settimana' : "{$this->validita_giorni} giorni";
        }

        return 'Senza scadenza';
    }

    /** "in 3 rate, ogni 2 mesi"; vuoto per la rata unica. */
    public function descrizioneRate(): string
    {
        $rate = $this->numeroRate();
        if ($rate === 1) {
            return '';
        }
        $ogni = $this->mesiTraRate();

        return "in {$rate} rate, ".($ogni === 1 ? 'ogni mese' : "ogni {$ogni} mesi");
    }

    public function etichetta(): string
    {
        $rate = $this->descrizioneRate();

        return $this->nome.' · '.$this->descrizioneDurata().' · € '.number_format((float) $this->prezzo, 2, ',', '.').($rate !== '' ? ' '.$rate : '');
    }
}
