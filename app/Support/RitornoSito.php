<?php

namespace App\Support;

use App\Models\Associazione;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Ritorno al sito dell'associazione dopo un'iscrizione, una donazione o una
 * prenotazione. Si torna solo al sito scritto nelle impostazioni: del
 * parametro `ritorno` contano il percorso e la query, e solo se l'host è lo
 * stesso.
 */
class RitornoSito
{
    private const COOKIE = 'ritorno_sito_';

    private const MINUTI = 1440;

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

    /**
     * Schema, host e porta del sito, per le intestazioni di sicurezza. Null se
     * il nome contiene altro che lettere, cifre, punti e trattini.
     */
    public static function origine(Associazione $associazione): ?string
    {
        $parti = self::parti((string) $associazione->moduli()->sito_web);

        return $parti !== null && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $parti['host']) === 1 ? $parti['origine'] : null;
    }

    /**
     * Pagina da cui si è arrivati agli eventi: fra la scelta e la prenotazione
     * ci sono l'accesso, la verifica dell'email e il pagamento. In un cookie
     * suo, perché quello di sessione (SameSite=strict) il browser non lo manda
     * tornando dal gateway o da una webmail.
     */
    public static function ricorda(Associazione $associazione, Request $request): void
    {
        $pagina = self::richiesto($associazione, $request->query('ritorno'));
        if ($pagina !== null) {
            Cookie::queue(self::COOKIE.$associazione->id, $pagina, self::MINUTI, sameSite: 'lax');
        }
    }

    /** Dove tornare dopo una prenotazione: ricontrollato, perché il sito scritto nelle impostazioni può cambiare. */
    public static function ricordato(Associazione $associazione, Request $request): ?string
    {
        return self::per($associazione, $request->cookie(self::COOKIE.$associazione->id));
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
