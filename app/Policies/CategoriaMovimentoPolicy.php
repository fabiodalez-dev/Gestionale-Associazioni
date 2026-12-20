<?php

namespace App\Policies;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Utente;
use App\Support\PerimetroSedi;
use Illuminate\Support\Facades\Gate;

/**
 * Categorie della prima nota (modalità ASD/SSD, issue #83). Vederle: come i
 * movimenti (economia.view). Crearle, modificarle ed eliminarle: natura,
 * aliquota IVA, codice di esenzione e IVA detraibile sono configurazione
 * fiscale di tutta l'associazione, quindi servono il permesso economia.* e
 * manageSettings sull'associazione, come per le altre impostazioni fiscali
 * (prima di questa pagina la natura si cambiava solo da lì). Un utente
 * limitato a delle sedi non le modifica. Il vincolo di tenant è garantito
 * dal global scope BelongsToAssociazione.
 */
class CategoriaMovimentoPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('economia.view');
    }

    public function create(Utente $utente): bool
    {
        $id = session('associazione_id') ?? $utente->associazione_id;

        return $utente->can('economia.create')
            && $this->gestisceFisco($utente, filled($id) ? Associazione::query()->find($id) : null);
    }

    public function update(Utente $utente, CategoriaMovimento $categoria): bool
    {
        return $utente->can('economia.update')
            && $this->gestisceFisco($utente, Associazione::query()->find($categoria->associazione_id));
    }

    public function delete(Utente $utente, CategoriaMovimento $categoria): bool
    {
        return $utente->can('economia.delete')
            && $this->gestisceFisco($utente, Associazione::query()->find($categoria->associazione_id));
    }

    private function gestisceFisco(Utente $utente, ?Associazione $associazione): bool
    {
        return $associazione !== null
            && PerimetroSedi::sediDi($utente) === null
            && Gate::forUser($utente)->allows('manageSettings', $associazione);
    }
}
