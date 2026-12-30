<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un bonifico di una distinta, con beneficiario, IBAN e importo del momento
 * in cui è nata.
 */
class Bonifico extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const ESITO_IN_CORSO = 'in_corso';

    public const ESITO_ESEGUITO = 'eseguito';

    /** Non partito o tornato indietro. */
    public const ESITO_RESPINTO = 'respinto';

    /** Registrato come eseguito, poi il pagamento è stato annullato: il file era già in banca. */
    public const ESITO_ANNULLATO = 'annullato';

    /**
     * Etichette lette dalla vista della distinta.
     *
     * @api
     *
     * @var array<string, string>
     */
    public const ESITI = [
        self::ESITO_IN_CORSO => 'In corso',
        self::ESITO_ESEGUITO => 'Eseguito',
        self::ESITO_RESPINTO => 'Respinto',
        self::ESITO_ANNULLATO => 'Annullato',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['iban', 'beneficiario'];

    protected $table = 'bonifici';

    protected $attributes = [
        'esito' => self::ESITO_IN_CORSO,
    ];

    protected $fillable = [
        'associazione_id',
        'distinta_id',
        'documento_type',
        'documento_id',
        'beneficiario',
        'iban',
        'importo',
        'causale',
        'esito',
    ];

    protected function casts(): array
    {
        return [
            'iban' => 'encrypted',
            'importo' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<DistintaBonifici, $this> */
    public function distinta(): BelongsTo
    {
        return $this->belongsTo(DistintaBonifici::class, 'distinta_id');
    }

    /** @return MorphTo<Model, $this> */
    public function documento(): MorphTo
    {
        return $this->morphTo();
    }

    /** Identificativo nel file: 35 caratteri al massimo, quindi l'UUID senza trattini. */
    public function riferimento(): string
    {
        return str_replace('-', '', $this->id);
    }
}
