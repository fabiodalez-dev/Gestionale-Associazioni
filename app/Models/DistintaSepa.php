<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\ScorporoIva;
use App\Support\TotaleDistinta;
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

    /**
     * @return HasMany<AddebitoSepa, $this>
     *
     * @api contati e sommati per nome da totaleScritto() e dall'elenco
     */
    public function insoluti(): HasMany
    {
        return $this->addebiti()->where('esito', AddebitoSepa::ESITO_INSOLUTO);
    }

    /** Accredito della banca all'esito, comprese le quote restituite dopo. */
    public function incassato(): float
    {
        return $this->addebiti->whereIn('esito', [AddebitoSepa::ESITO_INCASSATO, AddebitoSepa::ESITO_RESTITUITO])
            ->sum(fn (AddebitoSepa $a) => ScorporoIva::inCentesimi($a->importo)) / 100;
    }

    /**
     * Totale senza gli insoluti, per le pagine. Prima dell'esito non si sa
     * ancora che cosa arriva; una quota restituita dopo era stata accreditata.
     *
     * @api usato dalle viste
     */
    public function totaleScritto(): string
    {
        if ($this->esito_il === null) {
            return TotaleDistinta::scritto($this->totale, (float) $this->totale, []);
        }
        // L'elenco li conta già nella query: una distinta può avere migliaia di righe
        if (! array_key_exists('insoluti_count', $this->getAttributes())) {
            $this->loadCount('insoluti')->loadSum('insoluti', 'importo');
        }
        // Si tolgono dal totale: le righe di un socio eliminato per sempre non ci sono più, ma erano state incassate
        $insoluti = ScorporoIva::inCentesimi($this->getAttribute('insoluti_sum_importo') ?? 0);

        return TotaleDistinta::scritto($this->totale, (ScorporoIva::inCentesimi($this->totale) - $insoluti) / 100, ['insoluto' => (int) $this->getAttribute('insoluti_count')]);
    }
}
