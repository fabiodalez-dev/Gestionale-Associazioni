<?php

namespace App\Policies;

use App\Models\Esercizio;
use App\Models\RendicontoCassa;
use App\Models\Utente;

/**
 * Chiude chi gestisce il rendiconto; riapre solo chi amministra
 * l'associazione o ha il ruolo di presidente.
 */
class EsercizioPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('gestisci', RendicontoCassa::class);
    }

    public function riapri(Utente $utente, Esercizio $esercizio): bool
    {
        return $utente->isAdminAssociazione() || ($utente->hasRole('presidente') && $this->create($utente));
    }
}
