<?php

namespace App\Policies;

use App\Models\AttivitaAdmin;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Attività/promemoria admin (f.4 del piano "Gestione 2"): strumento
 * operativo interno di tutto lo staff, tranne chi ha solo la carica di
 * revisore (permesso attivita.gestire). L'isolamento per tenant è garantito
 * dal global scope di AttivitaAdmin (id di altri tenant → 404 sul binding).
 */
class AttivitaAdminPolicy
{
    use AuthorizesModulePermissions;

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'attivita.gestire', Utente::RUOLI);
    }

    public function create(Utente $utente): bool
    {
        return $this->viewAny($utente);
    }

    public function update(Utente $utente, AttivitaAdmin $attivita): bool
    {
        return $this->viewAny($utente);
    }

    public function delete(Utente $utente, AttivitaAdmin $attivita): bool
    {
        return $this->viewAny($utente);
    }
}
