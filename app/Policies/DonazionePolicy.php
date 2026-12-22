<?php

namespace App\Policies;

use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;

/**
 * Donazioni: l'elenco segue la prima nota; registrarle, rimborsarle e
 * vedere i riepiloghi con i codici fiscali spetta a chi gestisce l'economia
 * di tutta l'associazione.
 */
class DonazionePolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'economia';
    }

    public function viewAny(Utente $utente): bool
    {
        return $utente->can('economia.view');
    }
}
