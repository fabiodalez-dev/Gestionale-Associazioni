<?php

namespace App\Http\Controllers\Progetti;

use App\Http\Controllers\Controller;
use App\Models\IndicatoreProgetto;
use App\Models\Progetto;
use App\Models\RilevazioneIndicatore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Risultati di un progetto: li cura chi può modificare il progetto (#423). */
class IndicatoreController extends Controller
{
    public function store(Request $request, Progetto $progetto): RedirectResponse
    {
        Gate::authorize('update', $progetto);
        $dati = $this->valida($request);
        if ($progetto->indicatori()->count() >= IndicatoreProgetto::MASSIMO) {
            throw ValidationException::withMessages(['nome' => 'Un progetto può avere al massimo '.IndicatoreProgetto::MASSIMO.' risultati.']);
        }
        $progetto->indicatori()->create($dati + ['associazione_id' => $progetto->associazione_id, 'ordine' => (int) $progetto->indicatori()->max('ordine') + 1]);

        return $this->torna($progetto, 'Risultato aggiunto.');
    }

    public function update(Request $request, Progetto $progetto, IndicatoreProgetto $indicatore): RedirectResponse
    {
        $this->controlla($progetto, $indicatore);
        $indicatore->update($this->valida($request));

        return $this->torna($progetto, 'Risultato aggiornato.');
    }

    public function destroy(Progetto $progetto, IndicatoreProgetto $indicatore): RedirectResponse
    {
        $this->controlla($progetto, $indicatore);
        $indicatore->delete();

        return $this->torna($progetto, 'Risultato eliminato.');
    }

    public function rileva(Request $request, Progetto $progetto, IndicatoreProgetto $indicatore): RedirectResponse
    {
        $this->controlla($progetto, $indicatore);
        $request->merge(['valore' => $this->numero($request->input('valore'))]);
        $dati = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
            'valore' => ['required', 'decimal:0,2', 'gt:0', 'max:999999999'],
            'nota' => ['nullable', 'string', 'max:255'],
        ]);
        $indicatore->rilevazioni()->create($dati + ['associazione_id' => $indicatore->associazione_id]);

        return $this->torna($progetto, 'Valore aggiunto.');
    }

    public function eliminaRilevazione(Progetto $progetto, IndicatoreProgetto $indicatore, RilevazioneIndicatore $rilevazione): RedirectResponse
    {
        $this->controlla($progetto, $indicatore);
        abort_unless($rilevazione->indicatore_id === $indicatore->id, 404);
        $rilevazione->delete();

        return $this->torna($progetto, 'Valore eliminato.');
    }

    /** @return array<string, mixed> */
    private function valida(Request $request): array
    {
        $request->merge(['valore_previsto' => $this->numero($request->input('valore_previsto'))]);

        return $request->validate([
            'nome' => ['required', 'string', 'max:150'],
            'unita' => ['required', 'string', 'max:40'],
            'valore_previsto' => ['nullable', 'decimal:0,2', 'gt:0', 'max:999999999'],
        ], [], ['unita' => 'unità di misura', 'valore_previsto' => 'valore previsto']) + ['pubblico' => $request->boolean('pubblico')];
    }

    /** La virgola decimale, come si scrive in Italia. */
    private function numero(mixed $valore): mixed
    {
        return is_string($valore) ? str_replace(',', '.', trim($valore)) : $valore;
    }

    private function controlla(Progetto $progetto, IndicatoreProgetto $indicatore): void
    {
        Gate::authorize('update', $progetto);
        abort_unless($indicatore->progetto_id === $progetto->id, 404);
    }

    private function torna(Progetto $progetto, string $messaggio): RedirectResponse
    {
        return redirect()->to(route('progetti.show', $progetto).'#risultati')->with('success', $messaggio);
    }
}
