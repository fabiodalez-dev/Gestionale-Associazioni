<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Reverse proxy di cui fidarsi per l'IP del visitatore e l'HTTPS (#330), da
 * TRUSTED_PROXIES: solo indirizzi e reti precise. Il jolly «*» e le reti che
 * comprendono quasi tutto Internet si scartano, perché chiunque raggiunga il
 * server potrebbe farsi passare per un altro indirizzo.
 */
final class ProxyAttendibili
{
    /** Rete più ampia accettata: 10.0.0.0/8 e fc00::/7 sono le private più grandi. */
    private const PREFISSO_MINIMO_V4 = 8;

    private const PREFISSO_MINIMO_V6 = 7;

    /**
     * @return array{ammessi: list<string>, scartati: list<string>}
     */
    public static function leggi(?string $elenco): array
    {
        $esito = ['ammessi' => [], 'scartati' => []];
        foreach (array_unique(array_filter(array_map(trim(...), explode(',', (string) $elenco)), fn (string $v): bool => $v !== '')) as $voce) {
            $esito[self::valida($voce) ? 'ammessi' : 'scartati'][] = $voce;
        }

        return $esito;
    }

    private static function valida(string $voce): bool
    {
        [$ip, $prefisso] = [...explode('/', $voce, 2), null];
        $v6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (! $v6 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        if ($prefisso === null) {
            // 0.0.0.0 e :: non sono indirizzi di un proxy
            return ! IpUtils::checkIp($ip, ['0.0.0.0', '::']);
        }

        return ctype_digit($prefisso)
            && (int) $prefisso >= ($v6 ? self::PREFISSO_MINIMO_V6 : self::PREFISSO_MINIMO_V4)
            && (int) $prefisso <= ($v6 ? 128 : 32);
    }
}
