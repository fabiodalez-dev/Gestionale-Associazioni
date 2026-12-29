<?php

namespace App\Policies;

use App\Models\AzioneEsterna;
use App\Models\Utente;
use App\Policies\Concerns\PermessiModulo;
use Illuminate\Database\Eloquent\Model;

/**
 * Azioni esterne. Le gestisce chi può modificare le chiavi API e vede tutte le
 * sedi. Le usa chi può vedere e modificare i soci, nelle sue sedi: il programma
 * esterno può cambiare dati, quindi non basta la sola lettura. Su un evento, una
 * domanda di iscrizione o un progetto conta chi può modificare quello.
 */
class AzioneEsternaPolicy
{
    use PermessiModulo;

    protected function modulo(): string
    {
        return 'api';
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->puo($utente, 'update');
    }

    public function create(Utente $utente): bool
    {
        return $this->puo($utente, 'update');
    }

    public function delete(Utente $utente, AzioneEsterna $azione): bool
    {
        return $this->puo($utente, 'update', $azione);
    }

    public function avvia(Utente $utente, AzioneEsterna $azione, string $da = 'menu', ?Model $risorsa = null): bool
    {
        if ($azione->associazione_id !== $utente->associazione_id) {
            return false;
        }

        return isset(AzioneEsterna::RISORSE[$da])
            ? $risorsa !== null && $risorsa->getAttribute('associazione_id') === $azione->associazione_id && $utente->can($da === 'iscrizione' ? 'gestisci' : 'update', $risorsa)
            : $utente->can('soci.view') && $utente->can('soci.update');
    }
}
