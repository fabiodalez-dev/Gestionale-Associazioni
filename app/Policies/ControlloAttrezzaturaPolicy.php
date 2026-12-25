<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;
use Illuminate\Database\Eloquent\Model;

/** Controlli delle attrezzature: permessi del modulo spazi, come l'inventario. */
class ControlloAttrezzaturaPolicy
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

    public function view(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'view', $modello);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'spazi.create', self::FALLBACK);
    }

    public function update(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'update', $modello);
    }

    public function delete(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'delete', $modello);
    }

    private function puo(Utente $utente, string $azione, Model $modello): bool
    {
        return $this->allowed($utente, 'spazi.'.$azione, self::FALLBACK)
            && $utente->associazione_id === $modello->getAttribute('associazione_id');
    }
}
