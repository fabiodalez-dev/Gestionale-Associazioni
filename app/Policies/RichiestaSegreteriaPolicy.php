<?php

namespace App\Policies;

use App\Models\RichiestaSegreteria;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/**
 * Richieste dei soci alla segreteria. Il filtro per sede è nel modello: chi
 * segue alcune sedi risponde ai loro soci, ma non cambia le impostazioni.
 */
class RichiestaSegreteriaPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('segreteria.view');
    }

    public function view(Utente $utente, RichiestaSegreteria $richiesta): bool
    {
        return $utente->can('segreteria.view') && $utente->associazione_id === $richiesta->associazione_id;
    }

    public function update(Utente $utente, RichiestaSegreteria $richiesta): bool
    {
        return $utente->can('segreteria.update') && $utente->associazione_id === $richiesta->associazione_id;
    }

    public function delete(Utente $utente, RichiestaSegreteria $richiesta): bool
    {
        return $utente->can('segreteria.delete') && $utente->associazione_id === $richiesta->associazione_id;
    }

    public function impostazioni(Utente $utente): bool
    {
        return $utente->can('segreteria.update') && PerimetroSedi::sediDi($utente) === null;
    }
}
