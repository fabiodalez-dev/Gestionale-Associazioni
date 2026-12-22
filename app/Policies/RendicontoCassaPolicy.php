<?php

namespace App\Policies;

use App\Models\Utente;
use App\Support\PerimetroSedi;

/**
 * Rendiconto per cassa: stessi permessi della prima nota (economia.*), ma
 * solo per chi vede tutte le sedi. Il rendiconto è di tutta l'associazione:
 * un utente limitato a una sede ne vedrebbe una parte senza saperlo.
 */
class RendicontoCassaPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('economia.view') && PerimetroSedi::sediDi($utente) === null;
    }

    /** Classificare le categorie e scrivere saldi e annotazioni. */
    public function gestisci(Utente $utente): bool
    {
        return $utente->can('economia.update') && PerimetroSedi::sediDi($utente) === null;
    }

    /**
     * Aggiungere una categoria da qui: solo nome e tipo. Natura e IVA restano
     * quelle predefinite e si cambiano solo con CategoriaMovimentoPolicy.
     */
    public function creaCategoria(Utente $utente): bool
    {
        return $utente->can('economia.create') && $this->gestisci($utente);
    }
}
