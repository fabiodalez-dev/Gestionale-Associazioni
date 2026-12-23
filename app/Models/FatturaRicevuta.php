<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\ScorporoIva;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;

/**
 * Fattura di un fornitore, inserita a mano o letta dal file XML. Il pagamento
 * crea l'uscita in prima nota.
 */
class FatturaRicevuta extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const TIPO_NOTA_CREDITO = 'TD04';

    protected $table = 'fatture_ricevute';

    protected $attributes = [
        'tipo' => 'TD01',
        'imposta' => 0,
        'ritenuta' => 0,
    ];

    protected $fillable = [
        'associazione_id',
        'contatto_esterno_id',
        'categoria_id',
        'tipo',
        'fornitore',
        'numero',
        'data',
        'scadenza',
        'descrizione',
        'aliquota_iva',
        'imposta',
        'totale',
        'ritenuta',
        'pagata_il',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'scadenza' => 'date',
            'aliquota_iva' => 'decimal:2',
            'imposta' => 'decimal:2',
            'totale' => 'decimal:2',
            'ritenuta' => 'decimal:2',
            'pagata_il' => 'date',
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
     * @return BelongsTo<CategoriaMovimento, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaMovimento::class, 'categoria_id');
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereNull('pagata_il')
            ->whereDate('scadenza', '>=', $dal)->whereDate('scadenza', '<=', $al)->get()
            ->map(fn (FatturaRicevuta $f) => [
                'titolo' => ($f->isNotaCredito() ? 'Nota di credito ' : 'Pagare fattura ').$f->numero.' di '.$f->fornitore,
                'dettaglio' => '€ '.number_format($f->daPagare(), 2, ',', '.'),
                'data' => $f->scadenza,
                'url' => route('fatture-ricevute.index', ['anno' => $f->data->year]),
            ])->values()->all();
    }

    /** Importo del bonifico: la ritenuta d'acconto si versa a parte con l'F24. */
    public function daPagare(): float
    {
        return (ScorporoIva::inCentesimi($this->totale) - ScorporoIva::inCentesimi($this->ritenuta)) / 100;
    }

    public function isNotaCredito(): bool
    {
        return $this->tipo === self::TIPO_NOTA_CREDITO;
    }
}
