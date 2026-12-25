<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Attestato di partecipazione di un socio a un evento o a un corso. Uno solo
 * valido per socio e attività; annullato resta, con il suo codice di verifica.
 */
class AttestatoPartecipazione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    protected $table = 'attestati_partecipazione';

    protected $attributes = ['valido' => true];

    protected $fillable = [
        'associazione_id', 'socio_id', 'evento_id', 'corso_id', 'titolo', 'ore', 'testo', 'firmatario', 'ruolo_firmatario',
        'data_dal', 'data_al', 'valido', 'annullato_il', 'inviato_il',
    ];

    protected function casts(): array
    {
        return [
            'ore' => 'decimal:2',
            'data_dal' => 'date',
            'data_al' => 'date',
            'valido' => 'boolean',
            'annullato_il' => 'datetime',
            'inviato_il' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /** «il 12/03/2027» oppure «dal 12/03/2027 al 20/05/2027». */
    public function periodo(): string
    {
        return $this->data_dal->isSameDay($this->data_al)
            ? 'il '.$this->data_al->format('d/m/Y')
            : 'dal '.$this->data_dal->format('d/m/Y').' al '.$this->data_al->format('d/m/Y');
    }
}
