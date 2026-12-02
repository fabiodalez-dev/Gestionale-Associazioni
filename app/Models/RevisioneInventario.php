<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSede;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Revisione inventariale delle attrezzature (issue #64): sessione di conta
 * con perimetro facoltativo (sede, categoria, spazio o ubicazione). Le righe
 * sono lo snapshot congelato all'apertura; letture e importazioni sono
 * accettate solo finché la revisione è aperta.
 *
 * Le operazioni (apertura, letture, chiusura) passano da
 * App\Services\SpaziRisorse\RevisioneInventario.
 */
class RevisioneInventario extends Model
{
    use NelPerimetroSede;

    /** Sede vuota = revisione di tutta l'associazione. */
    public const SEDE_FACOLTATIVA = true;

    use BelongsToAssociazione;
    use HasUuids;

    public const STATO_APERTA = 'aperta';

    public const STATO_CHIUSA = 'chiusa';

    public const MANCANTI_NESSUNA_AZIONE = 'nessuna_azione';

    public const MANCANTI_SEGNATI_PERSI = 'segnati_persi';

    protected $table = 'revisioni_inventario';

    protected $fillable = [
        'associazione_id',
        'nome',
        'sede_id',
        'filtro_categoria',
        'filtro_spazio_id',
        'filtro_ubicazione',
        'stato',
        'aperta_da',
        'chiusa_da',
        'chiusa_at',
        'esito_mancanti',
    ];

    protected function casts(): array
    {
        return [
            'chiusa_at' => 'datetime',
        ];
    }

    public function isAperta(): bool
    {
        return $this->stato === self::STATO_APERTA;
    }

    /**
     * @return HasMany<RevisioneInventarioRiga, $this>
     */
    public function righe(): HasMany
    {
        return $this->hasMany(RevisioneInventarioRiga::class, 'revisione_id');
    }

    /**
     * @return HasMany<RevisioneInventarioLettura, $this>
     */
    public function letture(): HasMany
    {
        return $this->hasMany(RevisioneInventarioLettura::class, 'revisione_id');
    }

    /**
     * @return BelongsTo<Sede, $this>
     */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /**
     * @return BelongsTo<Spazio, $this>
     */
    public function filtroSpazio(): BelongsTo
    {
        return $this->belongsTo(Spazio::class, 'filtro_spazio_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function apertaDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'aperta_da');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function chiusaDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'chiusa_da');
    }
}
