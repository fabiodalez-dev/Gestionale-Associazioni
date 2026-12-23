<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\ScorporoIva;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fattura emessa in formato elettronico (FPR12/FPA12). La bozza si modifica;
 * all'emissione riceve numero e progressivo e il file XML resta salvato così
 * com'è, perché è quello caricato sul portale dell'Agenzia delle entrate.
 * Un'aliquota sola per fattura: basta per le entrate commerciali di
 * un'associazione e tiene uguali fattura e prima nota.
 */
class FatturaEmessa extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const STATO_BOZZA = 'bozza';

    public const STATO_EMESSA = 'emessa';

    public const TIPO_FATTURA = 'TD01';

    public const TIPO_NOTA_CREDITO = 'TD04';

    public const TIPI = [
        self::TIPO_FATTURA => 'Fattura',
        self::TIPO_NOTA_CREDITO => 'Nota di credito',
    ];

    public const ESIGIBILITA = [
        'I' => 'Immediata',
        'D' => 'Differita',
        'S' => 'Scissione dei pagamenti (enti pubblici)',
    ];

    protected $table = 'fatture_emesse';

    /** Il file si rilegge dalla fattura: fuori dal registro delle attività. */
    protected array $activityLogExcept = ['xml'];

    protected $attributes = [
        'tipo' => 'TD01',
        'stato' => 'bozza',
        'esigibilita' => 'I',
        'bollo' => false,
        'compensata' => false,
        'imponibile' => 0,
        'imposta' => 0,
        'totale' => 0,
    ];

    protected $fillable = [
        'associazione_id',
        'contatto_esterno_id',
        'fattura_collegata_id',
        'tipo',
        'stato',
        'anno',
        'numero',
        'progressivo_invio',
        'data',
        'scadenza',
        'causale',
        'cliente',
        'righe',
        'aliquota_iva',
        'natura_iva',
        'riferimento_normativo',
        'esigibilita',
        'bollo',
        'imponibile',
        'imposta',
        'totale',
        'xml',
        'incassata_il',
        'compensata',
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'numero' => 'integer',
            'progressivo_invio' => 'integer',
            'data' => 'date',
            'scadenza' => 'date',
            'cliente' => 'array',
            'righe' => 'array',
            'aliquota_iva' => 'decimal:2',
            'bollo' => 'boolean',
            'imponibile' => 'decimal:2',
            'imposta' => 'decimal:2',
            'totale' => 'decimal:2',
            'incassata_il' => 'date',
            'compensata' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ContattoEsterno, $this>
     */
    public function contattoEsterno(): BelongsTo
    {
        return $this->belongsTo(ContattoEsterno::class, 'contatto_esterno_id');
    }

    /**
     * @return BelongsTo<FatturaEmessa, $this>
     */
    public function fatturaCollegata(): BelongsTo
    {
        return $this->belongsTo(FatturaEmessa::class, 'fattura_collegata_id');
    }

    /**
     * Note di credito emesse su questa fattura.
     *
     * @return HasMany<FatturaEmessa, $this>
     */
    public function noteCredito(): HasMany
    {
        return $this->hasMany(FatturaEmessa::class, 'fattura_collegata_id')->where('stato', self::STATO_EMESSA);
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->with('noteCredito')->where('stato', self::STATO_EMESSA)->whereNull('incassata_il')
            ->whereDate('scadenza', '>=', $dal)->whereDate('scadenza', '<=', $al)->get()
            ->filter(fn (FatturaEmessa $f) => $f->isDaSaldare())
            ->map(fn (FatturaEmessa $f) => [
                'titolo' => 'Incassare '.$f->etichetta(),
                'dettaglio' => ($f->cliente['nome'] ?? '').', € '.number_format($f->daIncassare(), 2, ',', '.'),
                'data' => $f->scadenza,
                'url' => route('fatture.show', $f),
            ])->values()->all();
    }

    public function isBozza(): bool
    {
        return $this->stato === self::STATO_BOZZA;
    }

    public function numeroCompleto(): string
    {
        return $this->numero !== null ? $this->numero.'/'.$this->anno : 'bozza';
    }

    public function etichetta(): string
    {
        return mb_strtolower(self::TIPI[$this->tipo] ?? 'Fattura').' '.$this->numeroCompleto();
    }

    /** Importo del documento: con la scissione dei pagamenti l'ente pubblico versa l'IVA da sé. */
    public function importoDovuto(): float
    {
        return (float) ($this->esigibilita === 'S' ? $this->imponibile : $this->totale);
    }

    /**
     * Quanto resta da incassare, o da restituire per una nota di credito:
     * le note emesse prima dell'incasso riducono la fattura e si chiudono con lei.
     */
    public function daIncassare(): float
    {
        if ($this->compensata) {
            return 0.0;
        }

        $centesimi = ScorporoIva::inCentesimi((string) $this->importoDovuto())
            - $this->noteCredito->where('compensata', true)->sum(fn (FatturaEmessa $n) => ScorporoIva::inCentesimi((string) $n->importoDovuto()));

        return $centesimi / 100;
    }

    public function isDaSaldare(): bool
    {
        return ! $this->isBozza() && $this->incassata_il === null && $this->daIncassare() > 0;
    }
}
