<?php

namespace App\Plugin;

use App\Models\Associazione;
use App\Services\Plugin\AmbitiPlugin;
use Illuminate\Database\Eloquent\Collection;

/**
 * In quali associazioni vale un plugin, secondo la scelta del super admin.
 * Pagine, voci e permessi li controlla già il gestionale: serve a ciò che
 * gira da solo, come i comandi pianificati, e a chi reagisce a un evento.
 *
 * @api usata dai plugin
 */
class DoveAttivo
{
    public function __construct(private readonly AmbitiPlugin $ambiti) {}

    /** @return Collection<int, Associazione> quelle attive in cui vale, in ordine di nome */
    public function associazioni(string $plugin): Collection
    {
        return $this->ambiti->associazioni($plugin)->where('attiva', true)->get();
    }

    public function in(string $plugin, string $associazioneId): bool
    {
        return $this->ambiti->valeIn($plugin, $associazioneId);
    }
}
