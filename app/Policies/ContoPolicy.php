<?php

namespace App\Policies;

use App\Models\Conto;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/** Conti e casse: come la prima nota; chi è limitato a una sede usa i conti di quella. */
class ContoPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('economia.view');
    }

    public function view(Utente $utente, Conto $conto): bool
    {
        return $utente->can('economia.view');
    }

    /** Aprire e modificare i conti riguarda tutta l'associazione. */
    public function create(Utente $utente): bool
    {
        return $utente->can('economia.update') && PerimetroSedi::sediDi($utente) === null;
    }

    public function update(Utente $utente, Conto $conto): bool
    {
        return $this->create($utente);
    }

    public function delete(Utente $utente, Conto $conto): bool
    {
        return $this->create($utente);
    }

    /** Eliminare un giroconto. */
    public function annulla(Utente $utente, Conto $conto): bool
    {
        return $utente->can('economia.delete') && PerimetroSedi::puoModificare($utente, $conto);
    }

    /** Giroconti e conta di cassa. */
    public function muovi(Utente $utente, Conto $conto): bool
    {
        return $utente->can('economia.create') && PerimetroSedi::puoModificare($utente, $conto);
    }
}
