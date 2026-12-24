<?php

namespace App\Policies;

use App\Models\Abilitazione;
use App\Models\Istruttore;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Abilitazioni delle persone. Valgono anche per chi è limitato a una sede,
 * sui soci che vede. I controlli riservati (casellario) chiedono in più il
 * permesso abilitazioni.riservate.
 */
class AbilitazionePolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = [Utente::RUOLO_ADMIN_ASSOCIAZIONE];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'abilitazioni.view', self::FALLBACK);
    }

    public function view(Utente $utente, Abilitazione $abilitazione): bool
    {
        return $this->puo($utente, 'view', $abilitazione);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'abilitazioni.create', self::FALLBACK);
    }

    public function update(Utente $utente, Abilitazione $abilitazione): bool
    {
        return $this->puo($utente, 'update', $abilitazione);
    }

    public function delete(Utente $utente, Abilitazione $abilitazione): bool
    {
        return $this->puo($utente, 'delete', $abilitazione);
    }

    public function riservate(Utente $utente): bool
    {
        return $this->allowed($utente, 'abilitazioni.riservate', self::FALLBACK);
    }

    private function puo(Utente $utente, string $azione, Abilitazione $abilitazione): bool
    {
        return $this->allowed($utente, 'abilitazioni.'.$azione, self::FALLBACK)
            && $utente->associazione_id === $abilitazione->associazione_id
            && ($abilitazione->socio_id !== null || $utente->can('viewAny', Istruttore::class))
            && ($abilitazione->tipo?->riservata === false || $this->riservate($utente));
    }
}
