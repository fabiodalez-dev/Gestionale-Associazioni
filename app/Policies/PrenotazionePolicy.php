<?php

namespace App\Policies;

use App\Models\Account;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Tutela;
use App\Models\Utente;

/**
 * Autorizzazioni sulle prenotazioni per entrambe le guard:
 * - Account (frontend pubblico): solo le PROPRIE prenotazioni e quelle dei
 *   minori di cui è tutore;
 * - Utente (admin): prenotazioni del proprio tenant (super_admin: tutte).
 *
 * Le regole di STATO (annullabile entro la finestra, senza check-in, ecc.)
 * vivono nella macchina a stati (PrenotazioneService), non qui.
 */
class PrenotazionePolicy
{
    public function view(Account|Utente $user, Prenotazione $prenotazione): bool
    {
        if ($user instanceof Utente) {
            return $user->isSuperAdmin()
                || $user->associazione_id === $prenotazione->associazione_id;
        }

        if ($user->associazione_id !== $prenotazione->associazione_id) {
            return false;
        }

        if ($prenotazione->socio_tutelato_id === null && $user->id === $prenotazione->account_id) {
            return true;
        }

        $socioId = $prenotazione->socio_tutelato_id
            ?? Account::forAssociazione($prenotazione->associazione_id)->whereKey($prenotazione->account_id)->value('socio_id');

        return $socioId !== null && ($user->socio_id === $socioId
            || Tutela::attivePer($user)->where('socio_id', $socioId)->exists());
    }

    /**
     * Un account può prenotare solo eventi della propria associazione.
     */
    public function create(Account|Utente $user, Evento $evento): bool
    {
        return $user instanceof Account
            && $user->associazione_id === $evento->associazione_id;
    }

    /**
     * Il minore non annulla ciò che ha prenotato il tutore, finché un tutore
     * può farlo. Senza più tutori attivi (revoca, scadenza, 18 anni) la
     * prenotazione resta a lui, altrimenti nessuno potrebbe annullarla online.
     */
    public function annulla(Account|Utente $user, Prenotazione $prenotazione): bool
    {
        if (! $this->view($user, $prenotazione)) {
            return false;
        }

        return $user instanceof Utente
            || $prenotazione->socio_tutelato_id === null
            || $user->socio_id !== $prenotazione->socio_tutelato_id
            || ! Tutela::haTutoreAttivo($prenotazione->associazione_id, $prenotazione->socio_tutelato_id);
    }

    /**
     * Ricevuta di una prenotazione pagata: chi la vede e il tutore che l'ha
     * fatta, se è stata pagata durante la sua tutela, anche dopo la fine.
     */
    public function scaricaRicevuta(Account|Utente $user, Prenotazione $prenotazione): bool
    {
        return $this->view($user, $prenotazione)
            || ($user instanceof Account
                && Prenotazione::allTenants()->pagateInTutelaDa($user)->whereKey($prenotazione->id)->exists());
    }

    /**
     * Pagina di pagamento, checkout sul gateway ed esito:
     * SOLO il proprietario della prenotazione (mai l'admin).
     */
    public function paga(Account|Utente $user, Prenotazione $prenotazione): bool
    {
        return $user instanceof Account && $this->view($user, $prenotazione);
    }
}
