<?php

namespace App\Support\Sistema;

/**
 * Stato del mailer di piattaforma (MAIL_MAILER). Con 'log' o 'array' le
 * email non escono dal server: il wizard non ha più uno step email, quindi
 * la pagina di benvenuto e la dashboard del super admin lo segnalano finché
 * non si configura l'SMTP da Impostazioni di sistema.
 */
final class MailerDiPiattaforma
{
    /** @var list<string> */
    private const NON_SPEDISCONO = ['log', 'array'];

    public static function daConfigurare(): bool
    {
        return in_array((string) config('mail.default'), self::NON_SPEDISCONO, true);
    }
}
