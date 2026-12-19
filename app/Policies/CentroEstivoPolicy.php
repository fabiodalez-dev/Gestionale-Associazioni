<?php

namespace App\Policies;

use App\Models\CentroEstivo;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Centri estivi (#112): permessi centri_estivi.*.
 * - view: elenco, scheda, iscritti per periodo ed export CSV;
 * - create: nuovi centri e nuove iscrizioni;
 * - update: centro, periodi e servizi, modifica e annullamento delle iscrizioni;
 * - delete: eliminazione di centri, periodi e servizi senza iscrizioni.
 * Il super_admin bypassa tutto; le abilità sul singolo modello verificano
 * anche l'appartenenza al tenant.
 */
class CentroEstivoPolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = ['admin_associazione'];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'centri_estivi.view', self::FALLBACK);
    }

    public function view(Utente $utente, CentroEstivo $centro): bool
    {
        return $this->allowed($utente, 'centri_estivi.view', self::FALLBACK)
            && $this->stessoTenant($utente, $centro);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'centri_estivi.create', self::FALLBACK);
    }

    public function update(Utente $utente, CentroEstivo $centro): bool
    {
        return $this->allowed($utente, 'centri_estivi.update', self::FALLBACK)
            && $this->stessoTenant($utente, $centro);
    }

    public function delete(Utente $utente, CentroEstivo $centro): bool
    {
        return $this->allowed($utente, 'centri_estivi.delete', self::FALLBACK)
            && $this->stessoTenant($utente, $centro);
    }

    /** Nuova iscrizione al centro. */
    public function iscrivi(Utente $utente, CentroEstivo $centro): bool
    {
        return $this->allowed($utente, 'centri_estivi.create', self::FALLBACK)
            && $this->stessoTenant($utente, $centro);
    }

    private function stessoTenant(Utente $utente, CentroEstivo $centro): bool
    {
        return $utente->associazione_id === $centro->associazione_id;
    }
}
