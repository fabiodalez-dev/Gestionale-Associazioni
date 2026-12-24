<?php

namespace App\Policies;

use App\Models\ModuloOnline;
use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;

/** Moduli online: permessi delle comunicazioni, per chi vede tutte le sedi. */
class ModuloOnlinePolicy
{
    use PermessiModulo;

    /** Le risposte sono dati personali: servono a chi gestisce il modulo, non a chi guarda soltanto. */
    public function risposte(Utente $utente, ModuloOnline $modulo): bool
    {
        return $this->update($utente, $modulo);
    }

    protected function modulo(): string
    {
        return 'comunicazione';
    }
}
