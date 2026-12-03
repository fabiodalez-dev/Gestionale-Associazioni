<?php

namespace App\Policies;

use App\Models\Riunione;
use App\Models\Utente;
use App\Policies\Concerns\AuthorizesModulePermissions;
use App\Support\PerimetroSedi;

/**
 * Riunioni del direttivo (f.17-18 del piano "Organizzazione 3"): la
 * gestione delle riunioni è materia di governance e segue la famiglia
 * di permessi `struttura.*` (come progetti e contatti), riservata agli
 * admin dell'associazione (l'operatore non ha la famiglia struttura).
 */
class RiunionePolicy
{
    use AuthorizesModulePermissions;

    private const FALLBACK = [Utente::RUOLO_ADMIN_ASSOCIAZIONE];

    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function viewAny(Utente $utente): bool
    {
        return $this->allowed($utente, 'riunioni.view', self::FALLBACK);
    }

    public function view(Utente $utente, Riunione $riunione): bool
    {
        return $this->allowed($utente, 'riunioni.view', self::FALLBACK)
            && $this->stessoTenant($utente, $riunione);
    }

    /**
     * Pagina dell'appello di riunioni e assemblee (issue #74): chi vede le
     * riunioni oppure l'addetto al check-in (checkin.view), quest'ultimo
     * solo per le assemblee.
     */
    public function appello(Utente $utente, Riunione $riunione): bool
    {
        return ($this->allowed($utente, 'riunioni.view', self::FALLBACK)
            || ($this->allowed($utente, 'checkin.view', self::FALLBACK) && $this->appelloDaCheckin($utente, $riunione)))
            && $this->stessoTenant($utente, $riunione);
    }

    /**
     * Registrazione delle presenze all'appello (codice letto o presenza a un
     * clic): chi modifica la riunione oppure chi registra i check-in, ma
     * con i soli permessi del check-in unicamente sulle assemblee; le
     * presenze del direttivo restano a chi ha riunioni.update.
     */
    public function registraPresenze(Utente $utente, Riunione $riunione): bool
    {
        return ($this->allowed($utente, 'riunioni.update', self::FALLBACK)
            || ($this->allowed($utente, 'checkin.create', self::FALLBACK) && $this->appelloDaCheckin($utente, $riunione)))
            && $this->stessoTenant($utente, $riunione);
    }

    public function create(Utente $utente): bool
    {
        return $this->allowed($utente, 'riunioni.create', self::FALLBACK);
    }

    public function update(Utente $utente, Riunione $riunione): bool
    {
        return $this->allowed($utente, 'riunioni.update', self::FALLBACK)
            && $this->stessoTenant($utente, $riunione);
    }

    public function delete(Utente $utente, Riunione $riunione): bool
    {
        return $this->allowed($utente, 'riunioni.delete', self::FALLBACK)
            && $this->stessoTenant($utente, $riunione);
    }

    /**
     * L'appello elenca e registra gli aventi diritto di tutta l'associazione
     * (soci e deleghe fuori dallo scope di sede): chi ci arriva solo con i
     * permessi del check-in non deve essere limitato a qualche sede, e quei
     * permessi valgono solo per le assemblee, non per il direttivo.
     */
    private function appelloDaCheckin(Utente $utente, Riunione $riunione): bool
    {
        return $riunione->isAssemblea() && PerimetroSedi::sediDi($utente) === null;
    }

    private function stessoTenant(Utente $utente, Riunione $riunione): bool
    {
        return $utente->associazione_id === $riunione->associazione_id;
    }
}
