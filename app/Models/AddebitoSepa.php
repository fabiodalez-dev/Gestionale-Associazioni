<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quota di una distinta SEPA, con l'importo del momento dell'invio.
 */
class AddebitoSepa extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const ESITO_IN_CORSO = 'in_corso';

    public const ESITO_INCASSATO = 'incassato';

    public const ESITO_INSOLUTO = 'insoluto';

    /** Incassato e poi rimborsato al socio dalla sua banca. */
    public const ESITO_RESTITUITO = 'restituito';

    /**
     * Etichette lette dalla vista della distinta.
     *
     * @api
     *
     * @var array<string, string>
     */
    public const ESITI = [
        self::ESITO_IN_CORSO => 'In corso',
        self::ESITO_INCASSATO => 'Incassato',
        self::ESITO_INSOLUTO => 'Insoluto',
        self::ESITO_RESTITUITO => 'Restituito',
    ];

    protected $table = 'addebiti_sepa';

    protected $attributes = [
        'esito' => 'in_corso',
    ];

    protected $fillable = [
        'associazione_id',
        'distinta_id',
        'mandato_id',
        'quota_id',
        'importo',
        'descrizione',
        'esito',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<DistintaSepa, $this>
     */
    public function distinta(): BelongsTo
    {
        return $this->belongsTo(DistintaSepa::class, 'distinta_id');
    }

    /**
     * @return BelongsTo<MandatoSepa, $this>
     */
    public function mandato(): BelongsTo
    {
        return $this->belongsTo(MandatoSepa::class, 'mandato_id');
    }

    /**
     * @return BelongsTo<Quota, $this>
     */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class, 'quota_id');
    }

    /** Perché non va più mandato in banca, null se è tutto a posto. */
    public function daTogliere(): ?string
    {
        return match (true) {
            $this->esito !== self::ESITO_IN_CORSO => null,
            $this->quota === null => 'la quota non esiste più',
            $this->quota->isPagata() => 'la quota è già pagata',
            $this->mandato?->revocato_il !== null => 'il mandato è revocato',
            default => null,
        };
    }

    /** Il socio può farsi rimborsare per 8 settimane, 13 mesi se nega il mandato. */
    public function isContestabile(): bool
    {
        return $this->esito === self::ESITO_INCASSATO && $this->distinta?->addebito_il->copy()->addMonthsNoOverflow(13)->gt(OraItaliana::oggi()) === true;
    }
}
