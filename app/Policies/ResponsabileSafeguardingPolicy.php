<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;
use Illuminate\Database\Eloquent\Model;

/**
 * Incarico di responsabile safeguarding.
 * Chi può modificare la configurazione può anche aggiungere e togliere voci.
 */
class ResponsabileSafeguardingPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'struttura';
    }

    /** Gli allegati contengono il certificato del casellario. */
    public function view(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'update', $modello);
    }

    public function create(Utente $utente): bool
    {
        return $this->puo($utente, 'update');
    }

    public function delete(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'update', $modello);
    }
}
