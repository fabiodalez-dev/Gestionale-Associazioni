<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;

/** Tempi di conservazione: ridurre i dati richiede anche di poter eliminare i soci. */
class RegolaConservazionePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'struttura';
    }

    public function create(Utente $utente): bool
    {
        return $this->puo($utente, 'update');
    }

    /** Vedere l'elenco delle persone e ridurne i dati per sempre. */
    public function applica(Utente $utente): bool
    {
        return $this->puo($utente, 'update') && $utente->can('soci.delete');
    }
}
