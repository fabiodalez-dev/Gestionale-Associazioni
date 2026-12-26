<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;

/** Richieste di vedere i libri sociali: le gestisce chi tiene i verbali di tutta l'associazione. */
class RichiestaConsultazionePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'verbali';
    }

    /** Termine, modi ammessi e testo per i soci. */
    public function impostazioni(Utente $utente): bool
    {
        return $this->puo($utente, 'update');
    }
}
