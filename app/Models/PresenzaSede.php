<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSede;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ingresso registrato in sede dal kiosk delle presenze (issue #49):
 * socio con la tessera, socio cercato per nome oppure ospite.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string|null $sede_id
 * @property string|null $socio_id
 * @property string $metodo
 * @property string|null $nome_ospite
 * @property string|null $motivo
 * @property Carbon $entrata_at
 * @property string|null $registrata_da
 * @property Carbon|null $anonimizzata_at issue #52: socio e dati dell'ospite rimossi
 */
class PresenzaSede extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSede;

    public const METODO_TESSERA = 'tessera';

    public const METODO_NOME = 'nome';

    public const METODO_OSPITE = 'ospite';

    public const METODI = [self::METODO_TESSERA, self::METODO_NOME, self::METODO_OSPITE];

    /**
     * Un secondo passaggio della stessa persona nella stessa sede entro
     * questa finestra non aggiunge una riga (doppia scansione, tornelli).
     */
    public const FINESTRA_DUPLICATI_MINUTI = 5;

    /** Le presenze senza sede (associazione con una sola sede o nessuna) restano visibili. */
    public const SEDE_FACOLTATIVA = true;

    protected $table = 'presenze_sede';

    protected $fillable = [
        'associazione_id',
        'sede_id',
        'socio_id',
        'metodo',
        'nome_ospite',
        'motivo',
        'entrata_at',
        'registrata_da',
    ];

    protected function casts(): array
    {
        return [
            'entrata_at' => 'datetime',
            'anonimizzata_at' => 'datetime',
        ];
    }

    public function isOspite(): bool
    {
        return $this->metodo === self::METODO_OSPITE;
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Sede, $this>
     */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function operatore(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrata_da');
    }
}
