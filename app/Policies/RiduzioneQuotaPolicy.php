<?php

namespace App\Policies;

use App\Models\RiduzioneQuota;
use App\Models\Utente;
use App\Support\PerimetroSedi;

/** Le regole valgono per tutta l'associazione: chi è limitato a una sede le legge soltanto. */
class RiduzioneQuotaPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('quote.view');
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('quote.update') && PerimetroSedi::sediDi($utente) === null;
    }

    public function update(Utente $utente, RiduzioneQuota $riduzione): bool
    {
        return $this->create($utente);
    }

    public function delete(Utente $utente, RiduzioneQuota $riduzione): bool
    {
        return $this->create($utente);
    }
}
