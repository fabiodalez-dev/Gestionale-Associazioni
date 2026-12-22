<?php

namespace App\Policies;

use App\Models\ResponsabileSafeguarding;
use App\Models\SegnalazioneSafeguarding;
use App\Models\Utente;

/**
 * Una segnalazione la legge solo il responsabile a cui è stata inviata, anche
 * a incarico finito e finché non la passa al successore. Né amministratori né
 * super admin: potrebbe riguardare loro, e una nuova nomina non apre quelle
 * vecchie.
 */
class SegnalazioneSafeguardingPolicy
{
    public function viewAny(Utente $utente): bool
    {
        return $utente->associazione_id !== null
            && ResponsabileSafeguarding::query()->forAssociazione($utente->associazione_id)->where('utente_id', $utente->id)->exists();
    }

    public function update(Utente $utente, SegnalazioneSafeguarding $segnalazione): bool
    {
        return $segnalazione->associazione_id === $utente->associazione_id
            && $segnalazione->responsabile?->utente_id === $utente->id;
    }
}
