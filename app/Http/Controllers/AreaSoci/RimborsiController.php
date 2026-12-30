<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Concerns\ValidaRimborsoSpese;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Economia\DistintaRimborso;
use App\Services\Economia\RimborsiVolontari;
use App\Settings\RimborsiVolontariSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Richieste di rimborso spese del volontario, dall'area soci.
 */
class RimborsiController extends Controller
{
    use ValidaRimborsoSpese;

    public function index(Request $request): View
    {
        return view('area-soci.rimborsi', [
            'chilometri' => Associazione::query()->findOrFail($this->socio($request)->associazione_id)->impostazioni(RimborsiVolontariSettings::class),
            'rimborsi' => RimborsoSpese::query()->where('socio_id', $this->socio($request)->id)->orderByDesc('created_at')->paginate(15),
        ]);
    }

    public function store(Request $request, RimborsiVolontari $rimborsi): RedirectResponse
    {
        $dati = $this->validaSpese($request, ['dichiaro' => ['accepted']], ['dichiaro.accepted' => 'Conferma che le spese sono state sostenute davvero.']);

        $rimborsi->richiedi($this->socio($request), $dati['descrizione'], array_values($dati['voci']), array_values($request->file('file') ?? []), conto: self::conto($dati));

        return redirect()->route('area-soci.rimborsi')->with('success', 'Richiesta inviata.');
    }

    /** IBAN di una richiesta già inviata. */
    public function iban(Request $request, RimborsoSpese $rimborso, RimborsiVolontari $rimborsi): RedirectResponse
    {
        abort_unless($rimborso->socio_id === $this->socio($request)->id, 404);

        $rimborsi->scriviConto($rimborso, self::conto($request->validate(self::regoleConto())), volontario: true);

        return redirect()->route('area-soci.rimborsi')->with('success', 'Conto salvato.');
    }

    /** Nota spese di una propria richiesta. */
    public function distinta(Request $request, RimborsoSpese $rimborso, DistintaRimborso $distinta): Response
    {
        abort_unless($rimborso->socio_id === $this->socio($request)->id && $rimborso->tipo === RimborsoSpese::TIPO_SPESE, 404);

        return $distinta->risposta($rimborso);
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $socio;
    }
}
