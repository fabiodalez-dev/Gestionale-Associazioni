<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\ScorporoIva;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Distinta di addebiti SEPA: il file per la banca e, dopo la data di addebito,
 * l'esito delle singole quote.
 */
class DistintaSepa extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'distinte_sepa';

    protected $fillable = [
        'associazione_id',
        'addebito_il',
        'messaggio',
        'totale',
        'esito_il',
    ];

    protected function casts(): array
    {
        return [
            'addebito_il' => 'date',
            'totale' => 'decimal:2',
            'esito_il' => 'date',
        ];
    }

    /**
     * @return HasMany<AddebitoSepa, $this>
     */
    public function addebiti(): HasMany
    {
        return $this->hasMany(AddebitoSepa::class, 'distinta_id');
    }

    /** Accredito della banca all'esito, comprese le quote restituite dopo. */
    public function incassato(): float
    {
        return $this->addebiti->whereIn('esito', [AddebitoSepa::ESITO_INCASSATO, AddebitoSepa::ESITO_RESTITUITO])
            ->sum(fn (AddebitoSepa $a) => ScorporoIva::inCentesimi($a->importo)) / 100;
    }
}
