<?php

namespace App\Policies;

use App\Models\Evento;
use App\Models\Utente;

/** I saldi da incassare li vede chi vede gli eventi. */
class PagamentoPrenotazionePolicy
{
    public function viewAny(Utente $utente): bool
    {
        return $utente->can('viewAny', Evento::class);
    }
}
