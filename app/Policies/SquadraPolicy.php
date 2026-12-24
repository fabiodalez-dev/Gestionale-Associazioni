<?php

namespace App\Policies;

use App\Models\Convocazione;
use App\Models\Squadra;
use App\Models\Utente;
use App\Policies\Concerns\PermessiCorsi;
use App\Support\PerimetroSedi;
use Illuminate\Database\Eloquent\Model;

/**
 * Permessi del modulo corsi, per squadre e convocazioni. Chi è limitato a
 * delle sedi non modifica una squadra o una gara con soci di altre sedi:
 * ogni modifica riguarda (e avvisa) tutti.
 */
class SquadraPolicy
{
    use PermessiCorsi;

    private function nelPerimetro(Utente $utente, Model $record): bool
    {
        if (! PerimetroSedi::limitato()) {
            return true;
        }
        $squadra = $record instanceof Convocazione ? $record->squadra : $record;
        $persone = [$squadra instanceof Squadra ? $squadra->membri() : null, $record instanceof Convocazione ? $record->convocati() : null];
        foreach (array_filter($persone) as $relazione) {
            if ((clone $relazione)->conSocioPresente()->count() !== $relazione->withoutGlobalScopes()->conSocioPresente()->count()) {
                return false;
            }
        }

        return true;
    }
}
