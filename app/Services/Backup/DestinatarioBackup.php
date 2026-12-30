<?php

namespace App\Services\Backup;

use Spatie\Backup\Notifications\Notifiable;

/**
 * Chi riceve le email dei backup. L'email parte dentro il comando, ad archivio
 * già salvato: se la posta è ferma l'errore resta nel log, altrimenti il
 * comando crederebbe fallito il backup e lo rifarebbe da capo.
 */
class DestinatarioBackup extends Notifiable
{
    /** @param mixed $instance */
    public function notify($instance): void
    {
        rescue(fn () => parent::notify($instance));
    }
}
