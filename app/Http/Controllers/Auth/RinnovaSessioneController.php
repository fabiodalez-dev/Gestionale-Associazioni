<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * «Resta collegato» nell'avviso di scadenza: arrivare fin qui rinnova già la
 * sessione, la risposta dice solo se l'accesso c'era ancora.
 */
class RinnovaSessioneController extends Controller
{
    public function __invoke(Request $request, string $guardia): JsonResponse
    {
        $accesso = Auth::guard($guardia);

        return response()->json(['attiva' => $accesso instanceof SessionGuard && $request->session()->has($accesso->getName())]);
    }
}
