<?php

namespace App\Policies;

use App\Models\AzioneEsterna;
use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;

/**
 * Azioni esterne. Le gestisce chi può modificare le chiavi API e vede tutte le
 * sedi. Le usa chi può vedere e modificare i soci, nelle sue sedi: il programma
 * esterno può cambiare dati, quindi non basta la sola lettura.
 */
class AzioneEsternaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'api';
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->puo($utente, 'update');
    }

    public function create(Utente $utente): bool
    {
        return $this->puo($utente, 'update');
    }

    public function delete(Utente $utente, AzioneEsterna $azione): bool
    {
        return $this->puo($utente, 'update', $azione);
    }

    public function avvia(Utente $utente, AzioneEsterna $azione): bool
    {
        return $utente->can('soci.view') && $utente->can('soci.update')
            && $azione->associazione_id === $utente->associazione_id;
    }
}
