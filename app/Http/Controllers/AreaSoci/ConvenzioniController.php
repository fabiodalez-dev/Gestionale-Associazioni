<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Convenzione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Tessere\TesseraQrService;
use App\Support\OraItaliana;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Convenzioni riservate al socio, con il QR della tessera da mostrare.
 */
class ConvenzioniController extends Controller
{
    public function __invoke(Request $request, TesseraQrService $qr): View
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');
        $tessera = $socio->tessere()->where('stato', Tessera::STATO_ATTIVA)->whereDate('data_scadenza', '>=', OraItaliana::oggi())->orderByDesc('data_scadenza')->first();

        return view('area-soci.convenzioni', [
            'convenzioni' => Convenzione::query()->valide()->orderBy('nome')->get(),
            'tessera' => $tessera,
            'qr' => $tessera instanceof Tessera ? $qr->generateDataUri($qr->verificationUrl($tessera), 6) : null,
        ]);
    }
}
