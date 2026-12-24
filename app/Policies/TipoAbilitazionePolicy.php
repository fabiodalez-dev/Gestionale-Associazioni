<?php

namespace App\Policies;

use App\Policies\Concerns\PermessiModulo;

/** Catalogo e requisiti: valgono per tutta l'associazione, quindi solo per chi vede tutte le sedi. */
class TipoAbilitazionePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'abilitazioni';
    }
}
