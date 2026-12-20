<?php

namespace App\Policies;

use App\Models\CategoriaMovimento;
use App\Models\Utente;

/**
 * Categorie della prima nota (modalità ASD/SSD, issue #83): stessi permessi
 * economia.* dei movimenti. Il vincolo di tenant è garantito dal global
 * scope BelongsToAssociazione.
 */
class CategoriaMovimentoPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('economia.view');
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('economia.create');
    }

    public function update(Utente $utente, CategoriaMovimento $categoria): bool
    {
        return $utente->can('economia.update');
    }

    public function delete(Utente $utente, CategoriaMovimento $categoria): bool
    {
        return $utente->can('economia.delete');
    }
}
