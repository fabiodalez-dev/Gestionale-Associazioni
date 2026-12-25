<?php

namespace App\Policies;

use App\Models\Cessazione;
use App\Models\RichiestaRecesso;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/** Dimissioni online: le gestisce chi registra le cessazioni. */
class RichiestaRecessoPolicy
{
    public function update(Utente $utente, RichiestaRecesso $richiesta): bool
    {
        return $utente->can('create', Cessazione::class) && ($utente->isSuperAdmin() || $utente->associazione_id === $richiesta->associazione_id);
    }

    /** I testi valgono per tutta l'associazione. */
    public function impostazioni(Utente $utente): bool
    {
        return $utente->can('create', Cessazione::class) && ($utente->isSuperAdmin() || PerimetroSedi::sediDi($utente) === null);
    }
}
