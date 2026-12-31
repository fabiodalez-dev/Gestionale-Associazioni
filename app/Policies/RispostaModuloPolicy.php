<?php

namespace App\Policies;

use App\Models\RispostaModulo;
use App\Models\Utente;

/** Le risposte si leggono e si cancellano, non si modificano: l'istruttoria riguarda solo gli appunti dell'associazione. */
class RispostaModuloPolicy
{
    public function view(Utente $utente, RispostaModulo $risposta): bool
    {
        return $risposta->modulo !== null && $utente->can('risposte', $risposta->modulo);
    }

    public function update(Utente $utente, RispostaModulo $risposta): bool
    {
        return false;
    }

    public function istruisci(Utente $utente, RispostaModulo $risposta): bool
    {
        return $risposta->modulo?->istruttoria === true && $this->view($utente, $risposta);
    }

    public function delete(Utente $utente, RispostaModulo $risposta): bool
    {
        return $this->view($utente, $risposta);
    }
}
