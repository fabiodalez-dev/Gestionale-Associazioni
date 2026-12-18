<?php

namespace App\Policies;

use App\Models\Istruttore;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;

/**
 * Istruttori e compensi (#103): permessi istruttori.*.
 * - view: elenco, scheda, registro ore, riepilogo dei compensi ed export CSV;
 * - create / update / delete: anagrafica degli istruttori;
 * - update: anche registro delle ore e soglie dei compensi.
 * Il super_admin bypassa tutto; le abilità sul singolo modello verificano
 * anche l'appartenenza al tenant.
 */
class IstruttorePolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = ['admin_associazione'];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'istruttori.view', self::FALLBACK);
    }

    public function view(Utente $utente, Istruttore $istruttore): bool
    {
        return $this->allowed($utente, 'istruttori.view', self::FALLBACK)
            && $this->stessoTenant($utente, $istruttore);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'istruttori.create', self::FALLBACK);
    }

    public function update(Utente $utente, Istruttore $istruttore): bool
    {
        return $this->allowed($utente, 'istruttori.update', self::FALLBACK)
            && $this->stessoTenant($utente, $istruttore);
    }

    public function delete(Utente $utente, Istruttore $istruttore): bool
    {
        return $this->allowed($utente, 'istruttori.delete', self::FALLBACK)
            && $this->stessoTenant($utente, $istruttore);
    }

    /** Registro delle ore: aggiungere, correggere ed eliminare righe. */
    public function registraOre(Utente $utente, Istruttore $istruttore): bool
    {
        return $this->update($utente, $istruttore);
    }

    /** Soglie dei compensi dell'associazione. */
    public function gestisciSoglie(Utente $utente): bool
    {
        return $this->allowed($utente, 'istruttori.update', self::FALLBACK);
    }

    private function stessoTenant(Utente $utente, Istruttore $istruttore): bool
    {
        return $utente->associazione_id === $istruttore->associazione_id;
    }
}
