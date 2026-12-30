<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;
use Illuminate\Database\Eloquent\Model;

/**
 * Protocollo della corrispondenza. Per leggerlo serve anche protocollo.view:
 * chi consulta i verbali da fuori (il revisore) non legge la posta.
 */
class RegistrazioneProtocolloPolicy
{
    use PermessiModulo;

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('protocollo.view') && $this->puo($utente, 'view');
    }

    public function view(Utente $utente, Model $modello): bool
    {
        return $utente->can('protocollo.view') && $this->puo($utente, 'view', $modello);
    }

    /** Il promemoria manda email a tutti quelli che gestiscono il protocollo: lo accende uno di loro. */
    public function impostazioni(Utente $utente): bool
    {
        return $utente->can('protocollo.view') && $this->puo($utente, 'update');
    }

    protected function modulo(): string
    {
        return 'verbali';
    }
}
