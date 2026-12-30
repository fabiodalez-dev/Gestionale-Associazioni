<?php

namespace App\Models\Concerns;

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

    /** Link alla mappa: niente mappe incorporate, così nessuno riceve l'indirizzo di chi guarda la pagina. */
    public function mappa(): ?string
    {
        return $this->coordinate() === null ? null : "https://www.openstreetmap.org/?mlat={$this->latitudine}&mlon={$this->longitudine}#map=16/{$this->latitudine}/{$this->longitudine}";
    }
}
