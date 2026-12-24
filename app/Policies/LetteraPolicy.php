<?php

namespace App\Policies;

use App\Models\Lettera;
use App\Models\Utente;

/** Come l'invio delle email, più i soci: la lettera porta il loro indirizzo. */
class LetteraPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('email.view') && $utente->can('soci.view');
    }

    public function view(Utente $utente, Lettera $lettera): bool
    {
        return $this->viewAny($utente);
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('email.create') && $utente->can('soci.view');
    }

    public function delete(Utente $utente, Lettera $lettera): bool
    {
        return $this->create($utente);
    }
}
