<?php

namespace App\Policies\Concerns;

use App\Models\Utente;
use Illuminate\Database\Eloquent\Model;

/**
 * Permessi del modulo "Istruttori e compensi" (istruttori.view / create /
 * update / delete, modalità ASD/SSD, issue #83, fase 4) per istruttori,
 * ore e compensi. Il super_admin bypassa tutto; sul singolo record si
 * verifica anche il tenant.
 */
trait PermessiIstruttori
{
    public function before(Utente $utente, string $ability): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('istruttori.view');
    }

    public function view(Utente $utente, Model $record): bool
    {
        return $utente->can('istruttori.view') && $this->stessoTenant($utente, $record);
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('istruttori.create');
    }

    public function update(Utente $utente, Model $record): bool
    {
        return $utente->can('istruttori.update') && $this->stessoTenant($utente, $record);
    }

    public function delete(Utente $utente, Model $record): bool
    {
        return $utente->can('istruttori.delete') && $this->stessoTenant($utente, $record);
    }

    private function stessoTenant(Utente $utente, Model $record): bool
    {
        return $utente->associazione_id === null
            || $record->getAttribute('associazione_id') === $utente->associazione_id;
    }
}
