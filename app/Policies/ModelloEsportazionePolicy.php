<?php

namespace App\Policies;

use App\Models\ModelloEsportazione;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Modelli di esportazione: li crea e li usa chi vede i soci. I propri si
 * cambiano sempre, quelli condivisi solo con la modifica dei soci. Un modello
 * con dati di altri moduli (quote, tessere, tesseramenti) serve solo a chi li
 * vede, anche se è condiviso.
 */
class ModelloEsportazionePolicy
{
    use AuthorizesModulePermissions;

    private const RUOLI = [Utente::RUOLO_ADMIN_ASSOCIAZIONE, Utente::RUOLO_OPERATORE];

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'soci.view', self::RUOLI);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'soci.view', self::RUOLI);
    }

    /** Usarlo per esportare o copiarlo. */
    public function view(Utente $utente, ModelloEsportazione $modello): bool
    {
        return $this->allowed($utente, 'soci.view', self::RUOLI)
            && ($modello->isCondiviso() || $modello->user_id === $utente->id)
            && $modello->esportabileDa($utente);
    }

    public function update(Utente $utente, ModelloEsportazione $modello): bool
    {
        return $this->view($utente, $modello) && $this->delete($utente, $modello);
    }

    public function delete(Utente $utente, ModelloEsportazione $modello): bool
    {
        return $modello->isCondiviso()
            ? $this->allowed($utente, 'soci.update', self::RUOLI)
            : $this->allowed($utente, 'soci.view', self::RUOLI) && $modello->user_id === $utente->id;
    }

    /** Condividere un modello lo mette in mano a tutti gli operatori. */
    public function condividi(Utente $utente): bool
    {
        return $this->allowed($utente, 'soci.update', self::RUOLI);
    }
}
