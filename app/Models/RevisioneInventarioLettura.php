<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Singola lettura di un codice durante una revisione inventariale (issue
 * #64), con l'esito della classificazione e la sorgente (fotocamera,
 * lettore USB o file importato).
 */
class RevisioneInventarioLettura extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    /** Pezzo contato nel suo spazio (o senza spazio da confrontare). */
    public const ESITO_TROVATA = 'trovata';

    /** Pezzo contato, ma rilevato in uno spazio diverso da quello registrato. */
    public const ESITO_FUORI_POSTO = 'fuori_posto';

    /** Pezzo letto oltre quelli presenti: risulta in prestito, non entra nella conta. */
    public const ESITO_IN_PRESTITO = 'in_prestito';

    /** Codice che non corrisponde a nessuna attrezzatura della revisione. */
    public const ESITO_SCONOSCIUTA = 'sconosciuta';

    /** Lettura oltre i pezzi attesi: nessuna modifica alla conta. */
    public const ESITO_RIPETUTA = 'ripetuta';

    public const ESITI = [
        self::ESITO_TROVATA,
        self::ESITO_FUORI_POSTO,
        self::ESITO_IN_PRESTITO,
        self::ESITO_SCONOSCIUTA,
        self::ESITO_RIPETUTA,
    ];

    public const SORGENTE_USB = 'usb';

    public const SORGENTE_CAMERA = 'camera';

    public const SORGENTE_FILE = 'file';

    protected $table = 'revisioni_inventario_letture';

    protected $fillable = [
        'associazione_id',
        'revisione_id',
        'riga_id',
        'codice',
        'attrezzatura_id',
        'esito',
        'sorgente',
        'spazio_rilevato_id',
        'utente_id',
    ];

    /**
     * @return BelongsTo<RevisioneInventario, $this>
     */
    public function revisione(): BelongsTo
    {
        return $this->belongsTo(RevisioneInventario::class, 'revisione_id');
    }

    /**
     * @return BelongsTo<RevisioneInventarioRiga, $this>
     */
    public function riga(): BelongsTo
    {
        return $this->belongsTo(RevisioneInventarioRiga::class, 'riga_id');
    }

    /**
     * @return BelongsTo<Spazio, $this>
     */
    public function spazioRilevato(): BelongsTo
    {
        return $this->belongsTo(Spazio::class, 'spazio_rilevato_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'utente_id');
    }
}
