<?php

namespace App\Services\Accesso;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Righe per Fail2ban e CrowdSec (#334): accessi falliti, codici sbagliati,
 * chiavi API non valide e moduli compilati da programmi. Solo evento, tipo di
 * accesso e IP: email, chiavi e browser non finiscono mai nel file.
 *
 * Spento finché non c'è SECURITY_LOG_ENABLED=true. Un errore di scrittura non
 * ferma la richiesta.
 */
final class LogSicurezza
{
    /** Rifiuti dell'API da segnalare: senza credenziali o senza permesso non è un attacco. */
    private const MOTIVI_API = ['auth_invalid', 'key_disabled', 'key_expired', 'association_disabled', 'health_invalid'];

    public static function scrivi(string $evento, string $guard = '-', ?string $motivo = null): void
    {
        if (config('sicurezza.log.attivo') !== true) {
            return;
        }

        try {
            $ip = filter_var(request()->ip(), FILTER_VALIDATE_IP) ?: '-';
            Log::channel(config('sicurezza.log.canale') === 'syslog' ? 'sicurezza_syslog' : 'sicurezza')->warning(
                'evento='.self::parola($evento).' guard='.self::parola($guard).($motivo === null ? '' : ' motivo='.self::parola($motivo)).' ip='.$ip,
            );
        } catch (Throwable) {
            // Disco pieno o permessi sbagliati: chi sta entrando non deve accorgersene
        }
    }

    public static function api(string $motivo): void
    {
        if (in_array($motivo, self::MOTIVI_API, true)) {
            self::scrivi('api_auth_fallita', 'api', $motivo);
        }
    }

    /** Una parola sola: niente spazi né a capo, che permetterebbero di inventare una riga. */
    private static function parola(string $valore): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $valore), 0, 40) ?: '-';
    }
}
