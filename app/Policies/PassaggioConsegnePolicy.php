<?php

namespace App\Policies;

use App\Models\PassaggioConsegne;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/**
 * Passaggi di consegne: la lista mostra incarichi e accessi di una persona,
 * quindi la vede solo chi configura l'associazione e non è limitato a una sede.
 */
class PassaggioConsegnePolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('struttura.update') && PerimetroSedi::sediDi($utente) === null;
    }

    public function view(Utente $utente, PassaggioConsegne $passaggio): bool
    {
        return $this->viewAny($utente) && $utente->associazione_id === $passaggio->associazione_id;
    }

    public function create(Utente $utente): bool
    {
        return $this->viewAny($utente);
    }

    public function update(Utente $utente, PassaggioConsegne $passaggio): bool
    {
        return $this->view($utente, $passaggio);
    }

    /** Uno aperto per sbaglio lo toglie chi lo prepara; un verbale chiuso solo chi ha il permesso di eliminare. */
    public function delete(Utente $utente, PassaggioConsegne $passaggio): bool
    {
        return $this->view($utente, $passaggio) && (! $passaggio->chiuso() || $utente->can('struttura.delete'));
    }
}
