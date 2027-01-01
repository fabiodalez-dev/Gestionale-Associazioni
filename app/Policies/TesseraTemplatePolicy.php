<?php

namespace App\Policies;

use App\Models\TesseraTemplate;
use App\Models\Utente;

/** Disegno della tessera: stesso permesso che serve per salvare il testo del template. */
class TesseraTemplatePolicy
{
    public function before(Utente $utente, string $ability): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function create(Utente $utente): bool
    {
        return $utente->can('tessere.update');
    }

    public function update(Utente $utente, TesseraTemplate $template): bool
    {
        return $utente->can('tessere.update') && $this->stessoTenant($utente, $template);
    }

    public function delete(Utente $utente, TesseraTemplate $template): bool
    {
        return $utente->can('tessere.delete') && $this->stessoTenant($utente, $template);
    }

    private function stessoTenant(Utente $utente, TesseraTemplate $template): bool
    {
        return $utente->associazione_id === null || $template->associazione_id === $utente->associazione_id;
    }
}
