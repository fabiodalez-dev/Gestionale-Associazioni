<?php

namespace App\Policies;

use App\Models\MovimentoRicorrente;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/** Movimenti ricorrenti: l'elenco lo cambia chi modifica la prima nota, le date le registra chi può scriverci. */
class MovimentoRicorrentePolicy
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
        return $utente->can('economia.update');
    }

    public function update(Utente $utente, MovimentoRicorrente $ricorrente): bool
    {
        return $utente->can('economia.update') && PerimetroSedi::puoModificare($utente, $ricorrente);
    }

    /** Chi può solo modificare sospende la voce. */
    public function delete(Utente $utente, MovimentoRicorrente $ricorrente): bool
    {
        return $utente->can('economia.delete') && PerimetroSedi::puoModificare($utente, $ricorrente);
    }

    /** Registrare o saltare una data. */
    public function registra(Utente $utente, MovimentoRicorrente $ricorrente): bool
    {
        return $utente->can('economia.create') && PerimetroSedi::puoModificare($utente, $ricorrente);
    }
}
