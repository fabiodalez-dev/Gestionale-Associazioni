<?php

namespace App\Policies;

use App\Models\Chiusura;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;
use App\Support\PerimetroSedi;

/**
 * Policy calendario chiusure (#34): fa parte della configurazione
 * dell'associazione, quindi famiglia di permessi struttura.* (vedere con
 * struttura.view, gestire con struttura.update), con fallback per ruolo
 * quando i permessi non sono seedati. Un utente limitato a delle sedi
 * modifica solo le chiusure delle sue sedi.
 */
class ChiusuraPolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = ['admin_associazione'];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'struttura.view', self::FALLBACK);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'struttura.update', self::FALLBACK);
    }

    public function update(Utente $utente, Chiusura $chiusura): bool
    {
        return $this->allowed($utente, 'struttura.update', self::FALLBACK)
            && $utente->associazione_id === $chiusura->associazione_id
            && PerimetroSedi::puoModificare($utente, $chiusura);
    }

    public function delete(Utente $utente, Chiusura $chiusura): bool
    {
        return $this->update($utente, $chiusura);
    }
}
