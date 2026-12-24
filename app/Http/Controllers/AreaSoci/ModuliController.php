<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\ModuloOnline;
use App\Models\Socio;
use App\Services\Moduli\RaccoltaRisposte;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Moduli online in area soci. */
class ModuliController extends Controller
{
    public function index(Request $request): View
    {
        return view('area-soci.moduli.index', ['moduli' => self::moduli($this->socio($request))->orderBy('titolo')->get()]);
    }

    public function show(Request $request, ModuloOnline $modulo): View
    {
        $socio = $this->socio($request);
        $modulo = self::moduli($socio)->findOrFail($modulo->id);

        return view('area-soci.moduli.show', ['modulo' => $modulo, 'socio' => $socio, 'chiuso' => $modulo->chiusoPerche($socio)]);
    }

    public function store(Request $request, ModuloOnline $modulo, RaccoltaRisposte $risposte): RedirectResponse
    {
        $socio = $this->socio($request);
        $risposte->invia(self::moduli($socio)->findOrFail($modulo->id), $socio, $request);

        return redirect()->route('area-soci.moduli')->with('success', 'Risposta inviata. Grazie!');
    }

    /** @return Builder<ModuloOnline> */
    public static function moduli(Socio $socio): Builder
    {
        return ModuloOnline::query()->withoutGlobalScopes()->aperti()->where('associazione_id', $socio->associazione_id)
            ->whereIn('accesso', [ModuloOnline::PUBBLICO, ModuloOnline::SOCI]);
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');
        abort_unless($socio->isAttivo(), 403);

        return $socio;
    }
}
