<?php

namespace App\Support;

use App\Models\Associazione;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Pagine del sito pubblico mostrate dentro il sito dell'associazione, in un
 * iframe (#289): `?incorporato=1`, solo sulle rotte con il middleware
 * PaginaIncorporabile, o sui moduli online aperti a tutti, e solo se nelle
 * impostazioni c'è un sito. Dentro non
 * si agisce da collegati: i pulsanti aprono la pagina intera.
 */
class PaginaIncorporata
{
    private const ATTRIBUTO = 'pagina_incorporata';

    public static function attiva(Request $request, Associazione $associazione): void
    {
        $origine = $request->query('incorporato') === '1' && self::protetta() ? RitornoSito::origine($associazione) : null;
        if ($origine !== null) {
            $request->attributes->set(self::ATTRIBUTO, $origine);
        }
    }

    /** Chi può mostrarla lo dice solo la CSP: se è spenta nelle impostazioni di sistema, le pagine restano intere e chiuse. */
    public static function protetta(): bool
    {
        return (bool) config('csp.enabled');
    }

    /**
     * Il codice da incollare nel sito: la cornice e lo script che ne segue l'altezza.
     *
     * @param  array<string, string>  $parametri  altri parametri della rotta
     *
     * @api usato dalle viste struttura/configurazioni/_incorpora e moduli-online/show
     */
    public static function codice(Associazione $associazione, string $chiave, string $nome, string $rotta, array $parametri = []): string
    {
        $url = route($rotta, ['associazione' => $associazione->slug] + $parametri + ['incorporato' => 1]);
        $gestionale = Str::match('~^https?://[^/]+~', $url);
        $id = 'gestionale-'.$chiave;

        return '<iframe id="'.$id.'" src="'.e($url).'" title="'.e($nome).'" style="width:100%;height:700px;border:0" loading="lazy"></iframe>'."\n"
            .'<script>addEventListener("message",function(e){var f=document.getElementById("'.$id.'");if(f&&e.source===f.contentWindow&&e.origin==="'.$gestionale.'"&&e.data&&e.data.tipo==="gestionale-altezza"){f.style.height=Math.min(Math.max(Number(e.data.altezza)||0,150),20000)+"px"}})</script>';
    }

    /** L'unico sito che può mostrarla (oltre al gestionale), null se la pagina è intera. */
    public static function origine(Request $request): ?string
    {
        return $request->attributes->get(self::ATTRIBUTO);
    }

    /**
     * Da aggiungere ai link che dalla pagina incorporata aprono quella intera.
     * La lingua sta nella sessione, che da un altro dominio non arriva.
     *
     * @return array{ritorno?: string, lang?: string}
     */
    public static function versoIntera(Request $request, Associazione $associazione): array
    {
        return self::origine($request) === null ? [] : array_filter([
            'ritorno' => RitornoSito::richiesto($associazione, $request->query('ritorno')),
            'lang' => app()->isLocale('it') ? null : app()->getLocale(),
        ]);
    }

    /**
     * Da aggiungere ai link che restano dentro la pagina incorporata.
     *
     * @return array{incorporato?: string, ritorno?: string, lang?: string}
     */
    public static function restaDentro(Request $request, Associazione $associazione): array
    {
        return self::origine($request) === null ? [] : ['incorporato' => '1'] + self::versoIntera($request, $associazione);
    }

    /**
     * Un modulo dentro l'iframe funziona solo se il sito ha lo stesso dominio
     * del gestionale: altrimenti il browser non manda la sessione. Lo dice il
     * browser stesso; se tace si fa aprire la pagina intera.
     */
    public static function conSessione(Request $request): bool
    {
        return in_array($request->header('Sec-Fetch-Site'), ['same-origin', 'same-site', 'none'], true);
    }
}
