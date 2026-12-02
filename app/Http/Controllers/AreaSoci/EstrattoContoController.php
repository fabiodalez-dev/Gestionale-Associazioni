<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Soci\EstrattoContoController as EstrattoContoGestionale;
use App\Models\Socio;
use App\Services\Economia\EstrattoContoService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Estratto conto del socio nell'area soci (issue #61): le stesse righe della
 * scheda socio, in sola lettura, con le ricevute dei pagamenti e l'export
 * CSV. Il socio vede solo il proprio.
 */
class EstrattoContoController extends Controller
{
    public function __construct(private readonly EstrattoContoService $estrattoConto) {}

    public function index(Request $request): View
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return view('area-soci.estratto-conto', [
            'socio' => $socio,
            'righe' => $this->estrattoConto->righe($socio),
            'saldo' => $this->estrattoConto->saldo($socio),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return EstrattoContoGestionale::csv($this->estrattoConto->righe($socio), $socio);
    }
}
