<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\RendicontoCassa;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\EntratePerNatura;
use App\Settings\AsdFiscoSettings;
use App\Settings\EnteSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            // I controlli fiscali guardano solo le entrate
            'categorie' => CategoriaMovimento::query()->where('tipo', CategoriaMovimento::TIPO_ENTRATA)->orderBy('nome')->get(),
            'proprie' => EntratePerNatura::conNaturaPropria(...$calendario->giorni($anno)),
            'dati' => RendicontoCassa::query()->whereIn('anno', [$anno, $anno - 1])->get()->keyBy('anno'),
        ]);
    }

    public function ente(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        Gate::authorize('manageSettings', $associazione);
        $dati = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(EnteSettings::TIPI))],
            'regime_fiscale' => ['nullable', Rule::in(array_keys(EnteSettings::REGIMI)), function (string $campo, mixed $valore, \Closure $errore) use ($request): void {
                if ($valore === 'forfettario' && ! in_array($request->input('tipo'), ['odv', 'aps'], true)) {
                    $errore('Il forfettario dell\'art. 86 è solo per ODV e APS.');
                }
            }],
        ], [], ['regime_fiscale' => 'regime fiscale']);
        $associazione->impostazioni(EnteSettings::class)->aggiorna(['tipo' => $dati['tipo'], 'personalita_giuridica' => $request->boolean('personalita_giuridica')]
            + ($request->has('regime_fiscale') ? ['regime_fiscale' => $dati['regime_fiscale'] ?? ''] : []));

        return back()->with('success', 'Tipo di ente salvato.');
    }

    /** Natura delle categorie di entrata, per ogni ente: qui niente IVA, che resta alla modalità sportiva. */
    public function nature(Request $request): RedirectResponse
    {
        Gate::authorize('gestisci', RendicontoCassa::class);
        Gate::authorize('manageSettings', $this->associazione());
        $nature = $request->validate([
            'nature' => ['required', 'array'],
            'nature.*' => ['nullable', Rule::in(array_keys(AsdFiscoSettings::NATURE))],
        ])['nature'];

        DB::transaction(function () use ($nature): void {
            foreach (CategoriaMovimento::query()->where('tipo', CategoriaMovimento::TIPO_ENTRATA)->whereKey(array_keys($nature))->get() as $categoria) {
                $scelta = $nature[$categoria->id];
                $categoria->update(['natura' => $scelta ?? AsdFiscoSettings::NATURA_ISTITUZIONALE, 'natura_scelta' => $scelta !== null]);
            }
        });

        return back()->with('success', 'Natura delle categorie salvata.');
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
