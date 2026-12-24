<?php

namespace App\Policies;

use App\Models\Beneficiario;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;
use App\Support\PerimetroSedi;

/**
 * Beneficiari: un permesso per le schede e uno, più stretto, per chi consegna
 * e vede solo il codice. Entrambi per chi vede tutte le sedi.
 */
class BeneficiarioPolicy
{
    use AuthorizesModulePermissions;

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->puo($utente, 'beneficiari.gestire');
    }

    public function create(Utente $utente): bool
    {
        return $this->viewAny($utente);
    }

    public function view(Utente $utente, Beneficiario $beneficiario): bool
    {
        return $this->viewAny($utente) && $utente->associazione_id === $beneficiario->associazione_id;
    }

    public function update(Utente $utente, Beneficiario $beneficiario): bool
    {
        return $this->view($utente, $beneficiario);
    }

    public function delete(Utente $utente, Beneficiario $beneficiario): bool
    {
        return $this->view($utente, $beneficiario);
    }

    /** Cercare per codice o tessera e registrare un servizio. */
    public function consegnare(Utente $utente): bool
    {
        return $this->viewAny($utente) || $this->puo($utente, 'beneficiari.consegnare');
    }

    private function puo(Utente $utente, string $permesso): bool
    {
        return $this->allowed($utente, $permesso, [Utente::RUOLO_ADMIN_ASSOCIAZIONE]) && PerimetroSedi::sediDi($utente) === null;
    }
}
