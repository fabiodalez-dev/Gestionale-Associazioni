<?php

namespace App\Policies;

use App\Models\Utente;

/**
 * Gestione utenti amministratori: solo super_admin
 * (corregge la falla legacy di pages/amministratori.php — spec §3.1, §9.4).
 */
class UtentePolicy
{
    public function viewAny(Utente $utente): bool
    {
        return $utente->isSuperAdmin();
    }

    /**
     * Pagina "Ruoli e permessi": admin dell'associazione o super_admin.
     */
    public function gestisciRuoli(Utente $utente): bool
    {
        return $utente->isSuperAdmin() || $utente->isAdminAssociazione();
    }

    /**
     * Cariche assegnabili solo agli operatori dell'associazione corrente:
     * l'admin non può modificare sé stesso, altri admin o utenti di altre associazioni.
     */
    public function assegnaRuoli(Utente $utente, Utente $target): bool
    {
        if (! $this->gestisciRuoli($utente) || $target->ruolo !== Utente::RUOLO_OPERATORE) {
            return false;
        }

        $tenant = $utente->isSuperAdmin() ? session('associazione_id') : $utente->associazione_id;

        return $tenant !== null && $target->associazione_id === $tenant;
    }

    /**
     * Telefono e codici persi (#515): il super admin per chiunque, l'admin solo
     * per gli operatori della sua associazione. Mai per sé: dal profilo serve il codice.
     */
    public function azzeraDoppioFattore(Utente $utente, Utente $target): bool
    {
        if ($utente->id === $target->id) {
            return false;
        }

        return $utente->isSuperAdmin() || ($utente->isAdminAssociazione()
            && $target->ruolo === Utente::RUOLO_OPERATORE
            && $utente->associazione_id !== null
            && $target->associazione_id === $utente->associazione_id);
    }

    public function create(Utente $utente): bool
    {
        return $utente->isSuperAdmin();
    }

    public function update(Utente $utente, Utente $target): bool
    {
        return $utente->isSuperAdmin();
    }

    /**
     * Protezioni aggiunte rispetto al legacy (spec §9.16):
     * - divieto di auto-eliminazione;
     * - divieto di eliminare l'ultimo super_admin.
     */
    public function delete(Utente $utente, Utente $target): bool
    {
        if (! $utente->isSuperAdmin()) {
            return false;
        }

        if ($utente->id === $target->id) {
            return false;
        }

        if ($target->isSuperAdmin()) {
            $altriSuperAdmin = Utente::query()
                ->where('ruolo', Utente::RUOLO_SUPER_ADMIN)
                ->where('id', '<>', $target->id)
                ->count();

            return $altriSuperAdmin > 0;
        }

        return true;
    }
}
