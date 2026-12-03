<?php

namespace App\Support;

use App\Models\Utente;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Chi può usare lo scanner del check-in (pagina /tessere/checkin, kiosk) e
 * registrare gli ingressi (issue #74).
 *
 * Oltre ai permessi dedicati checkin.view / checkin.create restano validi
 * quelli che autorizzavano il check-in prima (eventi.update o tessere.view),
 * così nessun ruolo esistente perde l'accesso. Se un permesso non esiste
 * ancora (installazione aggiornata ma app:aggiorna-permessi non eseguito)
 * vale il fallback per ruolo delle Policy: admin dell'associazione e operatore.
 */
final class AccessoCheckin
{
    private const FALLBACK = [Utente::RUOLO_ADMIN_ASSOCIAZIONE, Utente::RUOLO_OPERATORE];

    /** Pagina dello scanner con l'elenco degli eventi. */
    public static function puoVedere(Utente $utente): bool
    {
        return self::almenoUno($utente, ['checkin.view', 'checkin.create', 'eventi.update', 'tessere.view']);
    }

    /** Registrazione di un ingresso (tessera, numero socio, biglietto). */
    public static function puoRegistrare(Utente $utente): bool
    {
        return self::almenoUno($utente, ['checkin.create', 'eventi.update', 'tessere.view']);
    }

    /**
     * @param  list<string>  $permessi
     */
    private static function almenoUno(Utente $utente, array $permessi): bool
    {
        if ($utente->isSuperAdmin()) {
            return true;
        }

        foreach ($permessi as $permesso) {
            try {
                if ($utente->hasPermissionTo($permesso)) {
                    return true;
                }
            } catch (PermissionDoesNotExist) {
                if (in_array($utente->ruolo, self::FALLBACK, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
