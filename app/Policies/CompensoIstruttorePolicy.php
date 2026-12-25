<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\PermessiIstruttori;
use Illuminate\Database\Eloquent\Model;

/**
 * Permessi del modulo istruttori (modalità ASD/SSD, issue #83, fase 4): vedi PermessiIstruttori.
 * Con compensi.view si leggono importi e soglie, non le schede degli istruttori.
 */
class CompensoIstruttorePolicy
{
    use PermessiIstruttori;

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('istruttori.view') || $utente->can('compensi.view');
    }

    public function view(Utente $utente, Model $record): bool
    {
        return $this->viewAny($utente) && $this->stessoTenant($utente, $record);
    }
}
