<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Misura del testo, contrasto e link sottolineati sul profilo di chi è
 * collegato: staff, socio o account del sito, ognuno con la sua rotta.
 */
class AspettoController extends Controller
{
    /** Le scelte arrivano nell'ordine del riquadro (partials/aspetto). */
    private const VALIDO = '/^(?:(?:grande|molto-grande)(?: |$))?(?:contrasto(?: |$))?(?:link)?$/D';

    public function __invoke(Request $request): Response
    {
        $dati = $request->validate(['aspetto' => ['present', 'nullable', 'string', 'max:40', 'regex:'.self::VALIDO]]);

        /** @var Model $persona */
        $persona = $request->user((string) $request->route()?->defaults['guardia']);
        // Non è un dato dell'anagrafica: niente registro delle modifiche né data di aggiornamento
        $persona->newQueryWithoutScopes()->toBase()->where('id', $persona->getKey())->update(['aspetto' => (string) $dati['aspetto']]);

        return response()->noContent();
    }
}
