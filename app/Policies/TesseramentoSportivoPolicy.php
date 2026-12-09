<?php

namespace App\Policies;

use App\Models\TesseramentoSportivo;
use App\Models\Utente;

/**
 * Tesseramenti sportivi (modalità ASD/SSD, issue #83): stessi permessi
 * delle tessere associative (tessere.view / create / update / delete). Il
 * super_admin bypassa tutto; sul singolo record si verifica anche il tenant.
 */
class TesseramentoSportivoPolicy
{
    public function before(Utente $utente, string $ability): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('tessere.view');
    }

    public function view(Utente $utente, TesseramentoSportivo $tesseramento): bool
    {
        return $utente->can('tessere.view') && $this->sameTenant($utente, $tesseramento);
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('tessere.create');
    }

    public function update(Utente $utente, TesseramentoSportivo $tesseramento): bool
    {
        return $utente->can('tessere.update') && $this->sameTenant($utente, $tesseramento);
    }

    public function delete(Utente $utente, TesseramentoSportivo $tesseramento): bool
    {
        return $utente->can('tessere.delete') && $this->sameTenant($utente, $tesseramento);
    }

    private function sameTenant(Utente $utente, TesseramentoSportivo $tesseramento): bool
    {
        return $utente->associazione_id === null
            || $tesseramento->associazione_id === $utente->associazione_id;
    }
}
