<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Scheda riservata del minore, scritta dal tutore. Dati sulla salute: cifrati,
 * fuori dal registro delle modifiche (che salva i valori in chiaro), dalla
 * ricerca e dalle API. Si passa da SchedeMinori.
 */
class SchedaMinore extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSedeTramite;

    protected $table = 'schede_minore';

    protected $fillable = ['associazione_id', 'socio_id', 'dati', 'aggiornata_il', 'compilata_da', 'consenso_il', 'firmata_il', 'firmata_da', 'firma_ip'];

    protected $hidden = ['dati', 'firma_ip'];

    /**
     * avvisi: allergie e farmaci, li vede chi segue il minore; note: solo la segreteria.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dati' => 'encrypted:array',
            'aggiornata_il' => 'datetime',
            'consenso_il' => 'datetime',
            'firmata_il' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
