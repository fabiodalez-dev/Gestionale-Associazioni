<?php

namespace App\Policies;

use App\Models\ContributoCinquePerMille;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/**
 * Cinque per mille: permessi della prima nota (economia.*), solo per chi
 * vede tutte le sedi, come il rendiconto per cassa. Il vincolo di tenant è
 * del global scope; il confronto qui vale come seconda difesa.
 */
class ContributoCinquePerMillePolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->puo($utente, 'economia.view');
    }

    public function view(Utente $utente, ContributoCinquePerMille $contributo): bool
    {
        return $this->puo($utente, 'economia.view', $contributo);
    }

    public function create(Utente $utente): bool
    {
        return $this->puo($utente, 'economia.create');
    }

    public function update(Utente $utente, ContributoCinquePerMille $contributo): bool
    {
        return $this->puo($utente, 'economia.update', $contributo);
    }

    public function delete(Utente $utente, ContributoCinquePerMille $contributo): bool
    {
        return $this->puo($utente, 'economia.delete', $contributo);
    }

    private function puo(Utente $utente, string $permesso, ?ContributoCinquePerMille $contributo = null): bool
    {
        return $utente->can($permesso)
            && PerimetroSedi::sediDi($utente) === null
            && ($contributo === null || $contributo->associazione_id === $utente->associazione_id);
    }
}
