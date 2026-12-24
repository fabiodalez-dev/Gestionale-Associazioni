<?php

namespace App\Policies;

use App\Models\Sinistro;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;
use App\Support\PerimetroSedi;

/** Registro degli infortuni: un permesso solo, per chi vede tutte le sedi. */
class SinistroPolicy
{
    use AuthorizesModulePermissions;

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'sinistri.gestire', [Utente::RUOLO_ADMIN_ASSOCIAZIONE]) && PerimetroSedi::sediDi($utente) === null;
    }

    public function create(Utente $utente): bool
    {
        return $this->viewAny($utente);
    }

    public function view(Utente $utente, Sinistro $sinistro): bool
    {
        return $this->viewAny($utente) && $utente->associazione_id === $sinistro->associazione_id;
    }

    public function update(Utente $utente, Sinistro $sinistro): bool
    {
        return $this->view($utente, $sinistro);
    }

    public function delete(Utente $utente, Sinistro $sinistro): bool
    {
        return $this->view($utente, $sinistro);
    }
}
