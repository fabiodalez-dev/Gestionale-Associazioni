<?php

namespace App\Policies;

use App\Models\CandidaturaVolontario;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Candidature dal sito: recapiti di persone che non sono ancora volontari.
 * Le legge solo chi gestisce il volontariato, non chi lo può soltanto vedere.
 */
class CandidaturaVolontarioPolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = [Utente::RUOLO_ADMIN_ASSOCIAZIONE, Utente::RUOLO_OPERATORE];

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'volontari.update', self::FALLBACK);
    }

    public function update(Utente $utente, CandidaturaVolontario $candidatura): bool
    {
        return $this->viewAny($utente) && ($utente->isSuperAdmin() || $utente->associazione_id === $candidatura->associazione_id);
    }

    public function delete(Utente $utente, CandidaturaVolontario $candidatura): bool
    {
        return $this->allowed($utente, 'volontari.delete', self::FALLBACK) && $this->update($utente, $candidatura);
    }
}
