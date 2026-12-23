<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\ConsegnaMateriale;
use App\Models\Socio;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Materiale del socio: sceglie la taglia finché non gli è stato consegnato.
 */
class MaterialeController extends Controller
{
    public function index(Request $request): View
    {
        return view('area-soci.materiale', ['consegne' => ConsegnaMateriale::query()->with('articolo')->where('socio_id', $this->socio($request)->id)->orderByDesc('created_at')->get()]);
    }

    public function taglia(Request $request, string $consegna): RedirectResponse
    {
        $consegna = ConsegnaMateriale::query()->with('articolo')->where('socio_id', $this->socio($request)->id)->whereNull('consegnato_il')->findOrFail($consegna);
        $consegna->update($request->validate(['taglia' => ['required', Rule::in($consegna->articolo?->nomiTaglie() ?? [])]]));

        return redirect()->route('area-soci.materiale')->with('success', 'Taglia salvata.');
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $socio;
    }
}
