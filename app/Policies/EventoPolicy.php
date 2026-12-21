<?php

namespace App\Policies;

use App\Models\Evento;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;
use App\Support\PerimetroSedi;

/**
 * Policy del modulo eventi: abilità mappate sui permessi spatie
 * (eventi.view / create / update / delete) con fallback per ruolo quando
 * i permessi non sono seedati. Il super_admin bypassa tutto; le abilità
 * sul singolo modello verificano anche l'appartenenza al tenant
 * (difesa in profondità oltre al global scope BelongsToAssociazione).
 */
class EventoPolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = ['admin_associazione', 'operatore'];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'eventi.view', self::FALLBACK);
    }

    public function view(Utente $utente, Evento $evento): bool
    {
        return $this->allowed($utente, 'eventi.view', self::FALLBACK)
            && $this->stessoTenant($utente, $evento);
    }

    /**
     * Kiosk, contatore e pagina presenze dell'evento (issue #74): chi vede
     * gli eventi oppure l'addetto al check-in (checkin.view).
     */
    public function checkin(Utente $utente, Evento $evento): bool
    {
        return ($this->allowed($utente, 'eventi.view', self::FALLBACK)
            || $this->allowed($utente, 'checkin.view', self::FALLBACK))
            && $this->stessoTenant($utente, $evento);
    }

    /**
     * Registrazione delle presenze in blocco: chi modifica l'evento oppure
     * chi registra i check-in, in entrambi i casi nel proprio perimetro di
     * sede (un utente limitato non registra presenze sugli eventi di altre
     * sedi né su quelli di tutta l'associazione, come per la modifica).
     */
    public function registraPresenze(Utente $utente, Evento $evento): bool
    {
        return ($this->allowed($utente, 'eventi.update', self::FALLBACK)
            || $this->allowed($utente, 'checkin.create', self::FALLBACK))
            && $this->stessoTenant($utente, $evento)
            && PerimetroSedi::puoModificare($utente, $evento);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'eventi.create', self::FALLBACK);
    }

    public function update(Utente $utente, Evento $evento): bool
    {
        return $this->allowed($utente, 'eventi.update', self::FALLBACK)
            && $this->stessoTenant($utente, $evento)
            && PerimetroSedi::puoModificare($utente, $evento);
    }

    public function delete(Utente $utente, Evento $evento): bool
    {
        return $this->allowed($utente, 'eventi.delete', self::FALLBACK)
            && $this->stessoTenant($utente, $evento)
            && PerimetroSedi::puoModificare($utente, $evento);
    }

    private function stessoTenant(Utente $utente, Evento $evento): bool
    {
        return $utente->associazione_id === $evento->associazione_id;
    }
}
