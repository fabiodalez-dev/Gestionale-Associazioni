<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mandato SEPA Core con cui il socio autorizza l'addebito delle quote sul
 * conto. L'IBAN è cifrato e resta fuori dal registro delle attività. Un
 * mandato mai usato per 36 mesi scade per le regole dello schema SEPA.
 */
class MandatoSepa extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Mesi senza addebiti dopo i quali il mandato non è più valido. */
    public const MESI_VALIDITA = 36;

    /** @var list<string> */
    protected array $activityLogExcept = ['iban'];

    protected $table = 'mandati_sepa';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'intestatario',
        'iban',
        'riferimento',
        'firmato_il',
        'revocato_il',
        'usato_il',
    ];

    protected function casts(): array
    {
        return [
            'iban' => 'encrypted',
            'firmato_il' => 'date',
            'revocato_il' => 'date',
            'usato_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    public function isValido(\DateTimeInterface $alGiorno): bool
    {
        return $this->revocato_il === null
            && ($this->usato_il ?? $this->firmato_il)->copy()->addMonths(self::MESI_VALIDITA)->gte($alGiorno);
    }

    public function ibanMascherato(): string
    {
        return substr($this->iban, 0, 4).' … '.substr($this->iban, -4);
    }
}
