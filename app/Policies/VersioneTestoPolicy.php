<?php

namespace App\Policies;

use App\Models\Utente;
use App\Models\VersioneTesto;
use App\Policies\Concerns\PermessiModulo;
use Illuminate\Database\Eloquent\Model;

/** Testi dell'associazione e registro delle prese visione, come gli altri registri della privacy. */
class VersioneTestoPolicy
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

    public function delete(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'update', $modello);
    }

    /** L'email a tutti i soci chiede anche il permesso di inviarne. */
    public function avvisa(Utente $utente, VersioneTesto $versione): bool
    {
        return $this->puo($utente, 'update', $versione) && $utente->can('email.create');
    }
}
