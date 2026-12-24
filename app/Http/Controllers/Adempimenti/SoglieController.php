<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RendicontoCassa;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Economia\CalendarioEsercizi;
use App\Settings\EnteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Soglie di legge: a che punto è l'associazione e cosa succede se le supera. */
class SoglieController extends Controller
{
    public function index(Request $request, ControlloSoglie $soglie): View
    {
        Gate::authorize('viewAny', RendicontoCassa::class);
        $associazione = $this->associazione();
        $calendario = CalendarioEsercizi::per($associazione);
        $anno = (int) ($request->validate(['anno' => ['nullable', 'integer', 'min:2000', 'max:'.$calendario->corrente()]])['anno'] ?? $calendario->corrente());

        return view('adempimenti.soglie', [
            'anno' => $anno,
            'calendario' => $calendario,
            'associazione' => $associazione,
            'ente' => $associazione->impostazioni(EnteSettings::class),
            'voci' => $soglie->calcola($associazione, $anno),
            'dati' => RendicontoCassa::query()->whereIn('anno', [$anno, $anno - 1])->get()->keyBy('anno'),
        ]);
    }

    public function ente(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        Gate::authorize('manageSettings', $associazione);
        $dati = $request->validate(['tipo' => ['required', Rule::in(array_keys(EnteSettings::TIPI))]]);
        $associazione->impostazioni(EnteSettings::class)->aggiorna(['tipo' => $dati['tipo'], 'personalita_giuridica' => $request->boolean('personalita_giuridica')]);

        return back()->with('success', 'Tipo di ente salvato.');
    }

    public function dati(Request $request): RedirectResponse
    {
        Gate::authorize('gestisci', RendicontoCassa::class);
        $dati = $request->validate([
            'anno' => ['required', 'integer', 'min:2001', 'max:'.CalendarioEsercizi::delTenant()->corrente()],
            'esercizi' => ['required', 'array:attuale,precedente'],
            'esercizi.*.totale_attivo' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'esercizi.*.dipendenti_medi' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999'],
        ], [], ['esercizi.*.totale_attivo' => 'totale dell\'attivo', 'esercizi.*.dipendenti_medi' => 'dipendenti medi']);
        foreach (['attuale' => 0, 'precedente' => 1] as $quale => $indietro) {
            RendicontoCassa::query()->updateOrCreate(
                ['associazione_id' => $this->associazione()->id, 'anno' => (int) $dati['anno'] - $indietro],
                ['totale_attivo' => $dati['esercizi'][$quale]['totale_attivo'] ?? null, 'dipendenti_medi' => $dati['esercizi'][$quale]['dipendenti_medi'] ?? null],
            );
        }

        return redirect()->route('soglie.index', ['anno' => $dati['anno']])->with('success', 'Dati salvati.');
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
