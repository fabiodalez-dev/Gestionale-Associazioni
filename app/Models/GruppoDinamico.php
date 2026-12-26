<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\Soci\SociFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class GruppoDinamico extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'gruppi_dinamici';

    protected $fillable = [
        'associazione_id',
        'nome_gruppo',
        'descrizione',
        'filtri_json',
    ];

    protected function casts(): array
    {
        return [
            'filtri_json' => 'array',
        ];
    }

    /**
     * Applica i filtri del gruppo a una query sui soci: solo le colonne
     * ammesse (SociFilter::GRUPPO_WHITELIST) con un valore semplice.
     *
     * @param  Builder<Socio>  $query
     * @return Builder<Socio>
     */
    public function applicaFiltri(Builder $query): Builder
    {
        $filtri = (array) $this->filtri_json;
        // Chi non è stato ammesso non è un socio: entra solo nel gruppo che chiede il suo stato
        if (($filtri['stato'] ?? null) !== Socio::STATO_NON_AMMESSO) {
            $query->where($query->qualifyColumn('stato'), '!=', Socio::STATO_NON_AMMESSO);
        }
        foreach ($filtri as $colonna => $valore) {
            if (in_array($colonna, SociFilter::GRUPPO_WHITELIST, true) && is_scalar($valore) && filled($valore)) {
                $query->where($query->qualifyColumn($colonna), $valore);
            }
        }

        return $query;
    }

    /** Il socio rientra nei filtri del gruppo? */
    public function contiene(Socio $socio): bool
    {
        return $socio->associazione_id === $this->associazione_id
            && $this->applicaFiltri(Socio::query()->withoutGlobalScope('sede')->whereKey($socio->id))->exists();
    }
}
