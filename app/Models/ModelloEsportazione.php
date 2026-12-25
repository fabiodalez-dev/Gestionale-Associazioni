<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\Soci\CampiEsportazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Modello di esportazione dei soci: quali colonne, in che ordine e con quale
 * formato. Senza user_id è condiviso con tutti gli operatori.
 *
 * @property list<array{campo: string, intestazione: string, valore: string|null}> $colonne
 */
class ModelloEsportazione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const FORMATI = ['xlsx' => 'Excel', 'csv' => 'CSV'];

    public const SEPARATORI = [';' => 'Punto e virgola', ',' => 'Virgola', 'tab' => 'Tabulazione', '|' => 'Barra verticale'];

    public const FORMATI_DATA = [
        'd/m/Y' => '31/12/2026',
        'd-m-Y' => '31-12-2026',
        'Y-m-d' => '2026-12-31',
        'dmY' => '31122026',
        'Ymd' => '20261231',
    ];

    public const MAX_COLONNE = 80;

    protected $table = 'modelli_esportazione';

    protected $fillable = ['associazione_id', 'user_id', 'nome', 'formato', 'separatore', 'formato_data', 'con_intestazioni', 'colonne'];

    protected function casts(): array
    {
        return ['con_intestazioni' => 'boolean', 'colonne' => 'array'];
    }

    public function isCondiviso(): bool
    {
        return $this->user_id === null;
    }

    /** @param  Builder<self>  $query */
    public function scopeVisibiliA(Builder $query, Utente $utente): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('user_id')->orWhere('user_id', $utente->id));
    }

    /** Vero se questa persona può vedere i dati di tutte le colonne. */
    public function esportabileDa(Utente $utente): bool
    {
        return array_intersect(array_column($this->colonne, 'campo'), CampiEsportazione::vietatiA($utente)) === [];
    }
}
