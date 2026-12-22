<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;
use Illuminate\Database\Eloquent\Model;

/**
 * Registro delle violazioni dei dati.
 * Chi può modificare la configurazione può anche aggiungere e togliere voci.
 */
class ViolazioneDatiPolicy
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
}
