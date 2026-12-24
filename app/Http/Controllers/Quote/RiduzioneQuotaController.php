<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Controller;
use App\Models\RiduzioneQuota;
use App\Services\Quote\CalcoloQuota;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Regole di riduzione e codici sconto. */
class RiduzioneQuotaController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', RiduzioneQuota::class);

        return view('quote.riduzioni', ['riduzioni' => RiduzioneQuota::query()->withCount('quote')->orderByDesc('attiva')->orderBy('nome')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', RiduzioneQuota::class);
        $dati = $this->dati($request);
        RiduzioneQuota::query()->create($dati + ['associazione_id' => (string) session('associazione_id')]);

        return redirect()->route('quote.riduzioni.index')->with('success', 'Riduzione aggiunta. Vale per le quote create da adesso.');
    }

    /** Attiva o sospende: le quote già create non cambiano. */
    public function update(Request $request, RiduzioneQuota $riduzione): RedirectResponse
    {
        Gate::authorize('update', $riduzione);
        $riduzione->update(['attiva' => $request->boolean('attiva')]);

        return redirect()->route('quote.riduzioni.index')->with('success', $riduzione->attiva ? 'Riduzione attiva.' : 'Riduzione sospesa.');
    }

    public function destroy(RiduzioneQuota $riduzione): RedirectResponse
    {
        Gate::authorize('delete', $riduzione);
        $riduzione->delete();

        return redirect()->route('quote.riduzioni.index')->with('success', 'Riduzione eliminata: le quote già ridotte restano come sono.');
    }

    /** @return array<string, mixed> */
    private function dati(Request $request): array
    {
        $tipo = $request->input('tipo');
        $request->merge(['codice' => $tipo === RiduzioneQuota::CODICE && is_string($request->input('codice')) ? CalcoloQuota::normalizza($request->input('codice')) : null]);
        $corsi = $request->input('ambito') !== 'associativa';

        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'tipo' => ['required', Rule::in(array_keys(RiduzioneQuota::TIPI))],
            'ambito' => ['required', Rule::in($tipo === RiduzioneQuota::INGRESSO ? ['associativa'] : array_keys(RiduzioneQuota::AMBITI))],
            // Un corso può avere più rate: un importo fisso si ripeterebbe su ognuna
            'percentuale' => [$corsi ? 'required' : 'required_without:importo', 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'lt:100'],
            'importo' => ['nullable', 'prohibits:percentuale', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999'],
            'dal_membro' => ['nullable', Rule::requiredIf($tipo === RiduzioneQuota::NUCLEO), 'integer', 'between:2,20'],
            'eta_min' => ['nullable', Rule::requiredIf($tipo === RiduzioneQuota::ETA && blank($request->input('eta_max'))), 'integer', 'between:0,120'],
            'eta_max' => ['nullable', 'integer', 'between:0,120', ...(filled($request->input('eta_min')) ? ['gte:eta_min'] : [])],
            'dal_mese' => ['nullable', Rule::requiredIf($tipo === RiduzioneQuota::INGRESSO), 'integer', 'between:1,12'],
            'codice' => ['nullable', Rule::requiredIf($tipo === RiduzioneQuota::CODICE), 'string', 'alpha_num:ascii', 'min:4', 'max:30', Rule::unique('riduzioni_quota', 'codice')->where('associazione_id', (string) session('associazione_id'))],
            'usi_massimi' => ['nullable', 'integer', 'between:1,1000000'],
            'dal' => ['nullable', 'date_format:Y-m-d'],
            'al' => ['nullable', 'date_format:Y-m-d', ...(filled($request->input('dal')) ? ['after_or_equal:dal'] : [])],
        ], [
            'ambito.in' => 'L\'iscrizione ad anno iniziato vale solo per la quota associativa.',
            'percentuale.required' => 'Per i corsi la riduzione si scrive in percentuale.',
            'percentuale.required_without' => 'Scrivi una percentuale o un importo.',
            'importo.prohibits' => 'Scrivi una percentuale o un importo, non tutti e due.',
            'percentuale.lt' => 'Per non far pagare la quota usa un tipo di socio con costo zero.',
        ], ['dal_membro' => 'familiare', 'eta_min' => 'età minima', 'eta_max' => 'età massima', 'dal_mese' => 'mese']);

        $campi = [RiduzioneQuota::NUCLEO => ['dal_membro'], RiduzioneQuota::ETA => ['eta_min', 'eta_max'], RiduzioneQuota::INGRESSO => ['dal_mese']][$tipo] ?? [];

        return [
            'nome' => $dati['nome'],
            'tipo' => $dati['tipo'],
            'ambito' => $dati['ambito'],
            'parametri' => array_map('intval', array_filter(array_intersect_key($dati, array_flip($campi)), fn ($v) => $v !== null)),
            'percentuale' => $dati['percentuale'] ?? null,
            'importo' => $dati['importo'] ?? null,
            'cumulabile' => $request->boolean('cumulabile'),
            'codice' => $dati['codice'] ?? null,
            'usi_massimi' => $tipo === RiduzioneQuota::CODICE ? ($dati['usi_massimi'] ?? null) : null,
            'dal' => $dati['dal'] ?? null,
            'al' => $dati['al'] ?? null,
        ];
    }
}
