<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Riga dell'estratto conto del socio (issue #61): un registro a sola
 * aggiunta. L'importo ha segno: positivo = addebito (il socio deve), negativo
 * = pagamento; uno storno ha l'importo opposto della riga che annulla. Il
 * saldo del socio è la somma degli importi.
 *
 * Le righe non si modificano né si cancellano mai: per correggere si storna
 * (una sola volta, storno_di_id è unico) e si registra la riga giusta.
 * manuale distingue lo storno deciso da un operatore da quello automatico
 * della sincronizzazione: il primo non viene annullato dalla successiva.
 */
class EstrattoContoRiga extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const TIPO_ADDEBITO = 'addebito';

    public const TIPO_PAGAMENTO = 'pagamento';

    public const TIPO_STORNO = 'storno';

    protected $table = 'estratto_conto_righe';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'sede_id',
        'tipo',
        'importo',
        'data',
        'descrizione',
        'metodo',
        'origine_type',
        'origine_id',
        'progressivo',
        'storno_di_id',
        'manuale',
        'registrato_da',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
            'data' => 'date',
            'progressivo' => 'integer',
            'manuale' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Le righe dell\'estratto conto non si modificano: va registrato uno storno.');
        });

        static::deleting(function (): void {
            throw new LogicException('Le righe dell\'estratto conto non si cancellano: va registrato uno storno.');
        });
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /** @return MorphTo<Model, $this> */
    public function origine(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<EstrattoContoRiga, $this> */
    public function stornoDi(): BelongsTo
    {
        return $this->belongsTo(self::class, 'storno_di_id');
    }

    /** @return HasOne<EstrattoContoRiga, $this> */
    public function storno(): HasOne
    {
        return $this->hasOne(self::class, 'storno_di_id');
    }

    /** @return BelongsTo<Utente, $this> */
    public function registratoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrato_da');
    }

    /**
     * Righe ancora valide: né storni né righe già stornate.
     *
     * @param  Builder<EstrattoContoRiga>  $query
     */
    public function scopeAttive(Builder $query): void
    {
        $query->where('tipo', '!=', self::TIPO_STORNO)
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')
                    ->from('estratto_conto_righe as s')
                    ->whereColumn('s.storno_di_id', 'estratto_conto_righe.id');
            });
    }

    public function isStorno(): bool
    {
        return $this->tipo === self::TIPO_STORNO;
    }
}
