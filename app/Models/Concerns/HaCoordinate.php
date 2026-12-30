<?php

namespace App\Models\Concerns;

use App\Support\Coordinate;

/**
 * Un punto sulla mappa in «latitudine» e «longitudine», tutte e due o nessuna.
 *
 * @property string|null $latitudine
 * @property string|null $longitudine
 */
trait HaCoordinate
{
    /** «45.464200, 9.190000», come le scrivono le mappe; null se non c'è un punto. */
    public function coordinate(): ?string
    {
        return $this->latitudine === null || $this->longitudine === null ? null : $this->latitudine.', '.$this->longitudine;
    }

    /** Link alla mappa. */
    public function mappa(): ?string
    {
        $coordinate = $this->coordinate();

        return $coordinate === null ? null : Coordinate::mappa($coordinate);
    }
}
