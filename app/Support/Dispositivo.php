<?php

namespace App\Support;

/** Browser e sistema in parole («Chrome su Windows»), senza versioni che cambiano da sole. */
final class Dispositivo
{
    // L'ordine conta: Edge e Opera si dichiarano anche Chrome, e Chrome anche Safari
    private const BROWSER = [
        'Edge' => '#Edg(e|A|iOS)?/#',
        'Opera' => '#OPR/|Opera#',
        'Samsung Internet' => '#SamsungBrowser/#',
        'Firefox' => '#Firefox/|FxiOS/#',
        'Chrome' => '#Chrome/|CriOS/|Chromium/#',
        'Safari' => '#Safari/#',
    ];

    private const SISTEMI = [
        'iPhone' => '#iPhone#',
        'iPad' => '#iPad#',
        'Android' => '#Android#',
        'Windows' => '#Windows#',
        'Mac' => '#Macintosh|Mac OS X#',
        'ChromeOS' => '#CrOS#',
        'Linux' => '#Linux#',
    ];

    public static function descrizione(?string $userAgent): string
    {
        return self::trova(self::BROWSER, (string) $userAgent, 'Browser sconosciuto')
            .' su '.self::trova(self::SISTEMI, (string) $userAgent, 'sistema sconosciuto');
    }

    /** @param  array<string, string>  $nomi */
    private static function trova(array $nomi, string $testo, string $altrimenti): string
    {
        foreach ($nomi as $nome => $modello) {
            if (preg_match($modello, $testo) === 1) {
                return $nome;
            }
        }

        return $altrimenti;
    }
}
