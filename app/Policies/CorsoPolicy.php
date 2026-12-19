<?php

namespace App\Policies;

use App\Models\Corso;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Corsi sportivi (#111): permessi corsi.*.
 * - view: elenco, scheda con piani e iscritti, export CSV degli iscritti;
 * - create: nuovi corsi;
 * - update: modifica del corso, piani tariffari, iscrizione e ritiro dei
 *   soci (con la generazione e l'eliminazione delle quote non pagate);
 * - delete: eliminazione di corsi e piani senza iscrizioni.
 * Il super_admin bypassa tutto; le abilità sul singolo corso verificano
 * anche l'appartenenza al tenant.
 */
class CorsoPolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = ['admin_associazione'];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'corsi.view', self::FALLBACK);
    }

    public function view(Utente $utente, Corso $corso): bool
    {
        return $this->allowed($utente, 'corsi.view', self::FALLBACK)
            && $this->stessoTenant($utente, $corso);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'corsi.create', self::FALLBACK);
    }

    public function update(Utente $utente, Corso $corso): bool
    {
        return $this->allowed($utente, 'corsi.update', self::FALLBACK)
            && $this->stessoTenant($utente, $corso);
    }

    public function delete(Utente $utente, Corso $corso): bool
    {
        return $this->allowed($utente, 'corsi.delete', self::FALLBACK)
            && $this->stessoTenant($utente, $corso);
    }

    /** Piani tariffari: aggiungere e modificare. */
    public function gestisciPiani(Utente $utente, Corso $corso): bool
    {
        return $this->update($utente, $corso);
    }

    /** Iscrizione e ritiro dei soci, con le loro quote. */
    public function gestisciIscrizioni(Utente $utente, Corso $corso): bool
    {
        return $this->update($utente, $corso);
    }

    private function stessoTenant(Utente $utente, Corso $corso): bool
    {
        return $utente->associazione_id === $corso->associazione_id;
    }
}
