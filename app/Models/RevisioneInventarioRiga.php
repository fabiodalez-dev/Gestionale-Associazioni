<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riga congelata di una revisione inventariale (issue #64): nome, codice e
 * spazio dell'attrezzatura all'apertura, pezzi attesi (quantita) e in
 * prestito, più i contatori delle letture (trovate e fuori posto).
 *
 * Invariante: attese = trovate + fuori_posto + in_prestito + mancanti.
 */
class RevisioneInventarioRiga extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'revisioni_inventario_righe';

    protected $fillable = [
        'associazione_id',
        'revisione_id',
        'attrezzatura_id',
        'nome',
        'codice_inventario',
        'categoria',
        'spazio_id',
        'spazio_nome',
        'ubicazione',
        'attese',
        'in_prestito',
        'trovate',
        'fuori_posto',
    ];

    protected function casts(): array
    {
        return [
            'attese' => 'integer',
            'in_prestito' => 'integer',
            'trovate' => 'integer',
            'fuori_posto' => 'integer',
        ];
    }

    /**
     * Pezzi ancora da trovare perché la conta torni.
     */
    public function mancanti(): int
    {
        return max(0, $this->attese - $this->trovate - $this->fuori_posto - $this->in_prestito);
    }

    /**
     * @return BelongsTo<RevisioneInventario, $this>
     */
    public function revisione(): BelongsTo
    {
        return $this->belongsTo(RevisioneInventario::class, 'revisione_id');
    }

    /**
     * @return BelongsTo<Attrezzatura, $this>
     */
    public function attrezzatura(): BelongsTo
    {
        return $this->belongsTo(Attrezzatura::class, 'attrezzatura_id');
    }
}
