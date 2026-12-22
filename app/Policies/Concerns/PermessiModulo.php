<?php

namespace App\Policies\Concerns;

use App\Models\Utente;
use App\Support\PerimetroSedi;
use Illuminate\Database\Eloquent\Model;

/**
 * Policy dei moduli senza sede: permessi "{modulo}.view/create/update/delete"
 * e solo per chi vede tutte le sedi, perché i dati sono di tutta
 * l'associazione. Il tenant è già nel global scope: qui è la seconda difesa.
 */
trait PermessiModulo
{
    abstract protected function modulo(): string;

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->puo($utente, 'view');
    }

    public function view(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'view', $modello);
    }

    public function create(Utente $utente): bool
    {
        return $this->puo($utente, 'create');
    }

    public function update(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'update', $modello);
    }

    public function delete(Utente $utente, Model $modello): bool
    {
        return $this->puo($utente, 'delete', $modello);
    }

    private function puo(Utente $utente, string $azione, ?Model $modello = null): bool
    {
        return $utente->can($this->modulo().'.'.$azione)
            && PerimetroSedi::sediDi($utente) === null
            && ($modello === null || $modello->getAttribute('associazione_id') === $utente->associazione_id);
    }
}
