<?php

namespace App\Services\Backup;

use Spatie\Backup\Notifications\Notifiable;
use Throwable;

/**
 * Chi riceve le email dei backup. L'email parte dentro il comando, ad archivio
 * già salvato: se la posta è ferma l'errore resta nel log e nella pagina,
 * altrimenti il comando crederebbe fallito il backup e lo rifarebbe da capo.
 */
class DestinatarioBackup extends Notifiable
{
    /** @param mixed $instance */
    public function notify($instance): void
    {
        try {
            parent::notify($instance);
        } catch (Throwable $errore) {
            report($errore);
            app(RegistroBackup::class)->emailNonPartita($errore);
        }
    }
}
