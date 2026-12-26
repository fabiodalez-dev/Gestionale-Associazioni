<?php

namespace Plugin\RegistroVisite\Http;

use App\Models\Socio;
use App\Plugin\SociScelti;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Plugin\RegistroVisite\Models\Impostazione;
use Plugin\RegistroVisite\Models\Visita;

class VisiteController
{
    public function index(): View
    {
        return $this->elenco(null);
    }

    /** Il socio di un'altra associazione o di un'altra sede non si trova: 404. */
    public function socio(Socio $socio): View
    {
        return $this->elenco($socio);
    }

    /** Dal modulo della pagina o dal pulsante nell'elenco dei soci. */
    public function segna(Request $request): RedirectResponse
    {
        $soci = SociScelti::daRichiesta($request);
        $nota = $request->validate(['nota' => ['nullable', 'string', 'max:200']])['nota'] ?? Impostazione::query()->first()?->nota;
        $oggi = now('Europe/Rome')->toDateString();

        DB::transaction(function () use ($soci, $nota, $oggi): void {
            foreach ($soci as $socio) {
                Visita::query()->create(['socio_id' => $socio, 'giorno' => $oggi, 'nota' => $nota]);
            }
        });

        return redirect()->route('plugin.registro-visite.index')->with('success', count($soci) === 1 ? 'Visita segnata.' : count($soci).' visite segnate.');
    }

    public function impostazioni(): View
    {
        return view('registro-visite::impostazioni', ['impostazione' => Impostazione::query()->first() ?? new Impostazione]);
    }

    public function salva(Request $request): RedirectResponse
    {
        $dati = $request->validate(['nota' => ['nullable', 'string', 'max:200'], 'mesi' => ['nullable', 'integer', 'between:1,120']]);
        (Impostazione::query()->first() ?? new Impostazione)->fill($dati)->save();

        return redirect()->route('plugin.registro-visite.impostazioni')->with('success', 'Impostazioni salvate.');
    }

    private function elenco(?Socio $socio): View
    {
        return view('registro-visite::visite', [
            'socio' => $socio,
            // whereHas lascia fuori anche i soci delle sedi che chi guarda non può vedere
            'visite' => Visita::query()->whereHas('socio')->with('socio')
                ->when($socio, fn ($q) => $q->where('socio_id', $socio->id))
                ->latest('giorno')->latest()->paginate(25),
        ]);
    }
}
