<?php

namespace App\Policies\Concerns;

use App\Models\Corso;
use App\Models\Utente;
use App\Support\PerimetroSedi;
use Illuminate\Database\Eloquent\Model;

/**
 * Permessi del modulo "Corsi, abbonamenti e carnet" (corsi.view / create /
 * update / delete, modalità ASD/SSD, issue #83) per corsi, piani,
 * iscrizioni e carnet. Il super_admin bypassa tutto; sul singolo record si
 * verifica anche il tenant.
 */
trait PermessiCorsi
{
    public function before(Utente $utente, string $ability): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('corsi.view');
    }

    public function view(Utente $utente, Model $record): bool
    {
        return $utente->can('corsi.view') && $this->stessoTenant($utente, $record);
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('corsi.create');
    }

    public function update(Utente $utente, Model $record): bool
    {
        return $utente->can('corsi.update') && $this->stessoTenant($utente, $record) && $this->nelPerimetro($utente, $record);
    }

    public function delete(Utente $utente, Model $record): bool
    {
        return $utente->can('corsi.delete') && $this->stessoTenant($utente, $record) && $this->nelPerimetro($utente, $record);
    }

    /**
     * Un corso si modifica o si elimina solo dentro il perimetro di sede
     * dell'utente: chi è limitato a delle sedi vede i corsi di tutta
     * l'associazione (sede vuota) ma non li tocca, come gli eventi.
     */
    private function nelPerimetro(Utente $utente, Model $record): bool
    {
        return ! $record instanceof Corso || PerimetroSedi::puoModificare($utente, $record);
    }

    private function stessoTenant(Utente $utente, Model $record): bool
    {
        return $utente->associazione_id === null
            || $record->getAttribute('associazione_id') === $utente->associazione_id;
    }
}
