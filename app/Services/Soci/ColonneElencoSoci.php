<?php

namespace App\Services\Soci;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Colonne dell'elenco soci (#207): quali si vedono e in che ordine sta
 * l'elenco. La scelta resta nel browser, in un cookie letto dal server:
 * così vale anche per la risposta AJAX e una colonna spenta non arriva
 * nemmeno nella pagina.
 */
class ColonneElencoSoci
{
    /** Colonne che si possono mostrare o nascondere, nell'ordine della tabella. Il nome c'è sempre. */
    public const COLONNE = [
        'numero_socio' => 'Numero socio',
        'codice_fiscale' => 'Codice fiscale',
        'telefono' => 'Telefono',
        'citta' => 'Città',
        'data_nascita' => 'Data di nascita',
        'data_iscrizione' => 'Data di iscrizione',
        'tessera' => 'Tessera',
        'categoria' => 'Categoria',
        'stato' => 'Stato',
        'contatti' => 'Contatti',
    ];

    /** L'elenco com'è senza scelte. */
    public const INIZIALI = ['tessera', 'categoria', 'stato', 'contatti'];

    /** Tutte le intestazioni che ordinano: i contatti sono solo pulsanti. */
    public const ORDINABILI = [
        'nome' => 'Nome',
        'numero_socio' => 'Numero socio',
        'codice_fiscale' => 'Codice fiscale',
        'telefono' => 'Telefono',
        'citta' => 'Città',
        'data_nascita' => 'Data di nascita',
        'data_iscrizione' => 'Data di iscrizione',
        'tessera' => 'Tessera',
        'categoria' => 'Categoria',
        'stato' => 'Stato',
    ];

    private const COOKIE = 'elenco_soci';

    private const DURATA_MINUTI = 60 * 24 * 365;

    /**
     * @param  list<string>  $visibili
     */
    private function __construct(public readonly array $visibili, public readonly string $ordine) {}

    public static function daRichiesta(Request $request): self
    {
        $salvate = json_decode((string) $request->cookie(self::COOKIE), true);
        $salvate = is_array($salvate) ? $salvate : [];

        return new self(
            is_array($salvate['colonne'] ?? null) ? self::ammesse($salvate['colonne']) : self::INIZIALI,
            self::ordineValido($salvate['ordina'] ?? null) ?? SociFilter::DEFAULTS['ordina'],
        );
    }

    /** @param  array<mixed>  $colonne */
    public function conColonne(array $colonne): self
    {
        return new self(self::ammesse($colonne), $this->ordine);
    }

    public function conOrdine(string $ordine): self
    {
        return new self($this->visibili, self::ordineValido($ordine) ?? $this->ordine);
    }

    public function ricorda(): void
    {
        Cookie::queue(self::COOKIE, (string) json_encode([
            'colonne' => $this->visibili,
            'ordina' => $this->ordine,
        ]), self::DURATA_MINUTI);
    }

    public function vede(string $colonna): bool
    {
        return in_array($colonna, $this->visibili, true);
    }

    /** «colonna» in ordine crescente, «-colonna» decrescente; null se non è fra quelle previste. */
    public static function ordineValido(mixed $ordine): ?string
    {
        return is_string($ordine) && preg_match('/\A-?([a-z_]+)\z/', $ordine, $m) === 1 && isset(self::ORDINABILI[$m[1]])
            ? $ordine
            : null;
    }

    /**
     * @param  array<mixed>  $colonne
     * @return list<string>
     */
    private static function ammesse(array $colonne): array
    {
        return array_values(array_filter(array_keys(self::COLONNE), fn (string $c) => in_array($c, $colonne, true)));
    }
}
