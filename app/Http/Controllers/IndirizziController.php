<?php

namespace App\Http\Controllers;

use App\Services\Sistema\ComuniItalianiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Suggerimenti per gli indirizzi (issue #60): comuni di un CAP e ricerca dei
 * comuni per nome, dal dataset locale. Stesse risposte per il gestionale,
 * l'area soci e il modulo pubblico /a/{slug}: i dati non dipendono dal tenant.
 */
class IndirizziController extends Controller
{
    public function __construct(private readonly ComuniItalianiService $comuni) {}

    public function cap(Request $request): JsonResponse
    {
        // Parametro letto per nome: nel gruppo pubblico la rotta ha anche lo slug
        return response()->json(['comuni' => $this->comuni->perCap((string) $request->route('cap'))]);
    }

    public function comuni(Request $request): JsonResponse
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);

        $risultati = array_map(fn (array $c) => [
            'nome' => $c['nome'],
            'sigla' => $c['sigla'],
            'cap' => $c['cap'],
        ], $this->comuni->cerca($q));

        return response()->json(['comuni' => $risultati]);
    }
}
