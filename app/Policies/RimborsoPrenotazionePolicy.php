<?php

namespace App\Policies;

use App\Models\RimborsoPrenotazione;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/** Rimborsi degli eventi: segnarli crea un'uscita, quindi servono i permessi della prima nota. */
class RimborsoPrenotazionePolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('economia.view');
    }

    public function update(Utente $utente, RimborsoPrenotazione $rimborso): bool
    {
        return $utente->can('economia.create')
            && $utente->associazione_id === $rimborso->associazione_id
            && PerimetroSedi::puoModificare($utente, $rimborso);
    }
}
