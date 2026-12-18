<?php

namespace App\Policies;

use App\Models\Carnet;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Carnet di ingressi del socio (issue #102): dati del socio, quindi la
 * famiglia di permessi soci (soci.view per vederli, soci.update per
 * aggiungerli, modificarli ed eliminarli), come le note interne. Il tenant
 * è garantito dal global scope. Un carnet con ingressi già registrati al
 * check-in non si elimina più: resta nel registro.
 */
class CarnetPolicy
{
    use AuthorizesModulePermissions;

    private const RUOLI = [Utente::RUOLO_ADMIN_ASSOCIAZIONE, Utente::RUOLO_OPERATORE];

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'soci.view', self::RUOLI);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'soci.update', self::RUOLI);
    }

    public function update(Utente $utente, Carnet $carnet): bool
    {
        return $this->allowed($utente, 'soci.update', self::RUOLI);
    }

    public function delete(Utente $utente, Carnet $carnet): bool
    {
        return $this->allowed($utente, 'soci.update', self::RUOLI)
            && ! $carnet->haIngressiRegistrati();
    }
}
