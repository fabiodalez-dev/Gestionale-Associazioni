<?php

namespace App\Support;

use App\Models\Associazione;

/**
 * Ritorno dal modulo di iscrizione al sito dell'associazione. Si torna solo
 * al sito scritto nelle impostazioni: del parametro `ritorno` contano il
 * percorso e la query, e solo se l'host è lo stesso.
 */
class RitornoSito
{
    /** Indirizzo a cui tornare, null se l'associazione non ha scritto un sito. */
    public static function per(Associazione $associazione, mixed $richiesto = null): ?string
    {
        $sito = $associazione->moduli()->sito_web;

        return $sito === null ? null : (self::pagina($sito, $richiesto) ?? $sito);
    }

    /** La pagina chiesta, null se non è una pagina del sito o è il sito stesso. */
    public static function richiesto(Associazione $associazione, mixed $richiesto): ?string
    {
        $sito = $associazione->moduli()->sito_web;
        $pagina = $sito === null ? null : self::pagina($sito, $richiesto);

        return $pagina === $sito ? null : $pagina;
    }

    private static function pagina(string $sito, mixed $richiesto): ?string
    {
        // Spazi, caratteri di controllo e barre rovesciate: i browser li
        // leggono in modo diverso da parse_url
        if (! is_string($richiesto) || strlen($richiesto) > 500 || preg_match('/[\x00-\x20\x7F\\\\]/', $richiesto) === 1) {
            return null;
        }

        $base = self::parti($sito);
        $pagina = self::parti($richiesto);
        if ($base === null || $pagina === null || $pagina['host'] !== $base['host'] || $pagina['porta'] !== $base['porta']) {
            return null;
        }

        // Ricostruito sull'origine scritta nelle impostazioni, mai copiato
        return $base['origine'].$pagina['percorso'];
    }

    /**
     * @return array{host: string, porta: ?int, origine: string, percorso: string}|null
     */
    private static function parti(string $url): ?array
    {
        $parti = parse_url($url);
        $schema = strtolower($parti['scheme'] ?? '');
        $host = strtolower($parti['host'] ?? '');
        if ($parti === false || ! in_array($schema, ['http', 'https'], true) || $host === '' || isset($parti['user']) || isset($parti['pass'])) {
            return null;
        }

        $porta = $parti['port'] ?? null;
        $porta = $porta === ($schema === 'https' ? 443 : 80) ? null : $porta;

        return [
            'host' => $host,
            'porta' => $porta,
            'origine' => $schema.'://'.$host.($porta === null ? '' : ':'.$porta),
            'percorso' => '/'.ltrim($parti['path'] ?? '', '/').(isset($parti['query']) ? '?'.$parti['query'] : '').(isset($parti['fragment']) ? '#'.$parti['fragment'] : ''),
        ];
    }
}
