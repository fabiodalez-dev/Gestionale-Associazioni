<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Host in rete interna che chi gestisce il server ammette dal file .env. */
final class HostInterni
{
    /** L'indirizzo https è nell'elenco? Voci separate da virgola: `host` (porta 443) o `host:porta`. */
    public static function ammesso(string $url, ?string $elenco): bool
    {
        $parti = parse_url(Str::lower($url));
        if (! is_array($parti) || ($parti['scheme'] ?? '') !== 'https' || isset($parti['user']) || ! isset($parti['host'])) {
            return false;
        }
        $cercato = $parti['host'].':'.($parti['port'] ?? 443);
        foreach (explode(',', Str::lower((string) $elenco)) as $voce) {
            $voce = trim($voce);
            if ($voce !== '' && $cercato === (preg_match('/:\d+$/', $voce) === 1 ? $voce : $voce.':443')) {
                return true;
            }
        }

        return false;
    }
}
