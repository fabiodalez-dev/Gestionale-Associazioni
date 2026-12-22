<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\FirmaDocumento;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Documenti che il socio deve firmare o ha firmato.
 */
class DocumentiDaFirmareController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('area-soci.firme', ['firme' => FirmaDocumento::query()->with('richiesta')->where('socio_id', $request->user('socio')?->getAuthIdentifier())->orderByDesc('created_at')->get()]);
    }
}
