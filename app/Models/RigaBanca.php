<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riga dell'estratto conto della banca importata da file: resta da abbinare
 * finché non è collegata a un movimento di prima nota o messa da parte.
 * L'impronta impedisce di importare due volte la stessa riga.
 */
class RigaBanca extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const STATO_NUOVA = 'nuova';

    public const STATO_ABBINATA = 'abbinata';

    public const STATO_IGNORATA = 'ignorata';

    public const STATI = [
        self::STATO_NUOVA => 'Da abbinare',
        self::STATO_ABBINATA => 'Abbinate',
        self::STATO_IGNORATA => 'Ignorate',
    ];

    protected $table = 'righe_banca';

    protected $attributes = [
        'stato' => 'nuova',
    ];

    protected $fillable = [
        'associazione_id',
        'data',
        'importo',
        'descrizione',
        'impronta',
        'stato',
        'movimento_id',
        'distinta_id',
        'pagamento_cumulativo_id',
        'nome_file',
        'conto_id',
        'distinta_bonifici_id',
        'riferimento',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'importo' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Conto, $this> */
    public function conto(): BelongsTo
    {
        return $this->belongsTo(Conto::class, 'conto_id');
    }

    /** Metodo dei movimenti che nascono dalla riga, secondo il tipo di conto: bonifico, se non si sa altro. */
    public function metodo(): string
    {
        $conto = $this->conto()->withoutGlobalScopes()->first();

        if ($conto?->tipo !== 'online') {
            return $conto?->tipo === 'carta' ? 'carta' : 'bonifico';
        }
        // Con più servizi sullo stesso conto vale quello nominato dalla riga o dal
        // file; altrimenti PayPal, l'unico di cui si leggono le attività
        $metodi = $conto->elencoMetodi();
        $testo = mb_strtolower($this->nome_file.' '.$this->descrizione);

        return collect($metodi)->first(fn (string $m) => str_contains($testo, $m))
            ?? (in_array('paypal', $metodi, true) ? 'paypal' : ($metodi[0] ?? 'bonifico'));
    }

    /**
     * @return BelongsTo<Movimento, $this>
     */
    public function movimento(): BelongsTo
    {
        return $this->belongsTo(Movimento::class, 'movimento_id');
    }

    /**
     * Distinta SEPA accreditata in un importo solo.
     *
     * @return BelongsTo<DistintaSepa, $this>
     */
    public function distinta(): BelongsTo
    {
        return $this->belongsTo(DistintaSepa::class, 'distinta_id');
    }

    /**
     * Distinta di bonifici in uscita addebitata in un importo solo.
     *
     * @return BelongsTo<DistintaBonifici, $this>
     */
    public function distintaBonifici(): BelongsTo
    {
        return $this->belongsTo(DistintaBonifici::class, 'distinta_bonifici_id');
    }

    /**
     * Bonifico unico per più quote.
     *
     * @return BelongsTo<PagamentoCumulativo, $this>
     */
    public function pagamentoCumulativo(): BelongsTo
    {
        return $this->belongsTo(PagamentoCumulativo::class, 'pagamento_cumulativo_id');
    }
}
