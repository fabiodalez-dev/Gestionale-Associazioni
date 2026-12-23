<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Controller;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Economia\RimborsiVolontari;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Richieste di rimborso spese del volontario, dall'area soci.
 */
class RimborsiController extends Controller
{
    public function index(Request $request): View
    {
        return view('area-soci.rimborsi', [
            'rimborsi' => RimborsoSpese::query()->where('socio_id', $this->socio($request)->id)->orderByDesc('created_at')->paginate(15),
        ]);
    }

    public function store(Request $request, RimborsiVolontari $rimborsi): RedirectResponse
    {
        // Le righe lasciate vuote nel modulo non contano
        $request->merge(['voci' => array_values(array_filter((array) $request->input('voci'), fn ($v) => is_array($v) && (filled($v['descrizione'] ?? null) || filled($v['importo'] ?? null))))]);
        $dati = $request->validate([
            'descrizione' => ['required', 'string', 'max:200'],
            'voci' => ['required', 'array', 'min:1', 'max:30'],
            'voci.*.data' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'voci.*.descrizione' => ['required', 'string', 'max:200'],
            'voci.*.importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999'],
            'voci.*.autocertificata' => ['nullable', 'boolean'],
            'file' => ['array', 'max:10'],
            'file.*' => ['file', 'mimes:'.AllegatiController::ESTENSIONI, 'max:10240'],
            'dichiaro' => ['accepted'],
        ], ['voci.required' => 'Scrivi almeno una spesa.', 'dichiaro.accepted' => 'Conferma che le spese sono state sostenute davvero.'], [
            'voci.*.data' => 'data', 'voci.*.descrizione' => 'descrizione', 'voci.*.importo' => 'importo',
        ]);

        $rimborsi->richiedi($this->socio($request), $dati['descrizione'], array_values($dati['voci']), array_values($request->file('file') ?? []));

        return redirect()->route('area-soci.rimborsi')->with('success', 'Richiesta inviata.');
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $socio;
    }
}
