<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/**
 * Firma elettronica semplice con codice monouso: chi, quando, da dove e con
 * quale canale ha ricevuto il codice. Il codice è salvato solo come hash.
 */
class FirmaDocumento extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const QUALITA = ['interessato' => 'Per me stesso', 'tutore' => 'Come genitore o tutore'];

    /** @var list<string> */
    protected array $activityLogExcept = ['codice', 'ip', 'user_agent'];

    protected $hidden = ['codice'];

    protected $table = 'firme_documento';

    protected $attributes = [
        'tentativi' => 0,
        'codici_oggi' => 0,
    ];

    protected $fillable = [
        'associazione_id',
        'richiesta_id',
        'socio_id',
        'canale',
        'codice',
        'codice_scade_il',
        'tentativi',
        'codici_oggi',
        'codici_il',
        'firmatario',
        'in_qualita_di',
        'firmato_il',
        'rifiutato_il',
        'ip',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'codice_scade_il' => 'datetime',
            'tentativi' => 'integer',
            'codici_oggi' => 'integer',
            'codici_il' => 'date',
            'firmato_il' => 'datetime',
            'rifiutato_il' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<RichiestaFirma, $this>
     */
    public function richiesta(): BelongsTo
    {
        return $this->belongsTo(RichiestaFirma::class, 'richiesta_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    public function aperta(): bool
    {
        return $this->firmato_il === null && $this->rifiutato_il === null && ! ($this->richiesta?->scaduta() ?? true);
    }

    /** Pagina di firma, valida fino alla scadenza della richiesta. */
    public function link(): string
    {
        return URL::temporarySignedRoute('firma.show', $this->richiesta?->scade_il->copy()->endOfDay() ?? now(), ['firma' => $this->id]);
    }
}
