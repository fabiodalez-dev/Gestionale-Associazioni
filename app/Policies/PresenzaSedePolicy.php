<?php

namespace App\Policies;

use App\Models\PresenzaSede;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Registro presenze in sede (issue #49), famiglia di permessi presenze.*:
 * - create: usare il kiosk (registrare gli ingressi, cercare i soci);
 * - view: riepilogo e statistiche;
 * - delete: togliere un ingresso registrato per errore.
 * Senza permessi seedati: admin e operatori.
 */
class PresenzaSedePolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = [Utente::RUOLO_ADMIN_ASSOCIAZIONE, Utente::RUOLO_OPERATORE];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'presenze.view', self::FALLBACK);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'presenze.create', self::FALLBACK);
    }

    public function delete(Utente $utente, PresenzaSede $presenza): bool
    {
        return $this->allowed($utente, 'presenze.delete', self::FALLBACK)
            && $utente->associazione_id === $presenza->associazione_id;
    }
}
