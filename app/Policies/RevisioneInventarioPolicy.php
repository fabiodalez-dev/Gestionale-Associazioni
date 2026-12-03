<?php

namespace App\Policies;

use App\Models\RevisioneInventario;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;
use App\Support\PerimetroSedi;

/**
 * Policy delle revisioni inventariali (issue #64): stessi permessi spazi.*
 * dell'inventario. Segnare i pezzi mancanti come persi modifica quantità e
 * stato delle attrezzature, quindi è riservato all'admin dell'associazione.
 */
class RevisioneInventarioPolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = ['admin_associazione', 'operatore'];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'spazi.view', self::FALLBACK);
    }

    public function view(Utente $utente, RevisioneInventario $revisione): bool
    {
        return $this->allowed($utente, 'spazi.view', self::FALLBACK)
            && $this->stessoTenant($utente, $revisione);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'spazi.create', self::FALLBACK);
    }

    /**
     * Registrare letture, importare file e chiudere la revisione. Un utente
     * limitato a delle sedi lavora solo sulle revisioni di una sua sede, non
     * su quelle di tutta l'associazione (che vede ma non modifica).
     */
    public function update(Utente $utente, RevisioneInventario $revisione): bool
    {
        return $this->allowed($utente, 'spazi.update', self::FALLBACK)
            && $this->stessoTenant($utente, $revisione)
            && PerimetroSedi::puoModificare($utente, $revisione);
    }

    public function segnaPerse(Utente $utente, RevisioneInventario $revisione): bool
    {
        return $utente->isAdminAssociazione()
            && $this->update($utente, $revisione);
    }

    private function stessoTenant(Utente $utente, RevisioneInventario $revisione): bool
    {
        return $utente->associazione_id === $revisione->associazione_id;
    }
}
