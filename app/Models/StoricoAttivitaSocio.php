<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Storico attività del socio (append-only, fail-safe nel legacy).
 * Non usa LogsActivity: è esso stesso una tabella di log.
 */
class StoricoAttivitaSocio extends Model
{
    /** Tipi che iniziano così riportano quote e importi: si leggono con quote.view. */
    public const PREFISSO_PAGAMENTI = 'Pagamento';

    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSedeTramite;

    protected $table = 'storico_attivita_socio';

    public $timestamps = false;

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'utente_id',
        'tipo_attivita',
        'descrizione',
        'dettagli_json',
        'data_attivita',
    ];

    protected function casts(): array
    {
        return [
            'dettagli_json' => 'array',
            'data_attivita' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'utente_id');
    }
}
