<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/** Righe di un socio che non è nel cestino, di qualunque sede. */
trait ConSocioPresente
{
    /** @param  Builder<static>  $query */
    public function scopeConSocioPresente(Builder $query): void
    {
        $query->whereHas('socio', fn (Builder $q) => $q->withoutGlobalScopes()->whereNull($q->qualifyColumn('deleted_at')));
    }
}
