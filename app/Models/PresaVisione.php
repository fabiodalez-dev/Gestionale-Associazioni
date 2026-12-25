<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chi ha confermato di aver letto quale versione, e quando. Non è un
 * consenso: quelli stanno in Consenso.
 */
class PresaVisione extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const MODI = [
        'area_soci' => 'Area soci',
        'account' => 'Account del sito',
        'tutore' => 'Account del tutore',
        'link' => 'Link ricevuto per email',
        'carta' => 'Su carta',
    ];

    public $timestamps = false;

    protected $table = 'prese_visione';

    protected $fillable = ['associazione_id', 'versione_id', 'socio_id', 'account_id', 'confermata_da', 'modo', 'registrata_da', 'confermata_at'];

    protected function casts(): array
    {
        return ['confermata_at' => 'datetime'];
    }

    /** @return BelongsTo<VersioneTesto, $this> */
    public function versione(): BelongsTo
    {
        return $this->belongsTo(VersioneTesto::class, 'versione_id');
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }
}
