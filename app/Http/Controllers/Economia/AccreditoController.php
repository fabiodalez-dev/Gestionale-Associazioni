<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Conto;
use App\Models\IncassoOnline;
use App\Models\Movimento;
use App\Services\Economia\AccreditiOnline;
use App\Settings\CommissioniSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Accrediti dei pagamenti online: quali incassi ha versato ogni bonifico del gateway. */
class AccreditoController extends Controller
{
    public function __construct(private readonly AccreditiOnline $accrediti) {}

    public function index(): View
    {
        Gate::authorize('viewAny', Conto::class);

        return view('economia.conti.accrediti', [
            'regole' => $this->associazione()->impostazioni(CommissioniSettings::class),
            'gruppi' => $this->accrediti->daAccreditare()->groupBy(fn (IncassoOnline $i) => $i->gateway.'|'.$i->movimento?->conto_id),
            'conti' => Conto::query()->where('attivo', true)->orderBy('nome')->get(),
            'fatti' => IncassoOnline::query()->with(['giroconto.a'])->whereHas('movimento')->whereNotNull('giroconto_id')->latest('data')->limit(500)->get()
                ->groupBy('giroconto_id')->sortByDesc(fn ($righe) => $righe->first()?->giroconto?->data)->take(20),
        ]);
    }

    public function regole(Request $request): RedirectResponse
    {
        Gate::authorize('create', Conto::class);
        $dati = $request->validate([
            'attive' => ['boolean'],
            'dal' => ['nullable', 'required_if_accepted:attive', 'date_format:Y-m-d', 'before_or_equal:'.$this->oggi()],
        ], ['dal.required_if_accepted' => 'Scegli da quale giorno partire.'], ['dal' => 'data di partenza']);
        $associazione = $this->associazione();
        $associazione->impostazioni(CommissioniSettings::class)->aggiorna(['attive' => $request->boolean('attive'), 'dal' => $dati['dal'] ?? '']);
        $this->accrediti->raccogli($associazione);

        return redirect()->route('conti.accrediti.index')->with('success', 'Impostazioni salvate. Le commissioni si leggono ogni ora.');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Movimento::class);
        $dati = $request->validate([
            'da_conto_id' => ['required', 'uuid'],
            'a_conto_id' => ['required', 'uuid', 'different:da_conto_id'],
            'incassi' => ['required', 'array', 'max:1000'],
            'incassi.*' => ['uuid', 'distinct'],
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->oggi()],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'trattenuto' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'residuo' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
        ], ['incassi.required' => 'Scegli almeno un incasso.'], ['a_conto_id' => 'conto di arrivo', 'importo' => 'importo accreditato']);
        // Con i global scope: solo conti dell'associazione e delle proprie sedi
        $da = Conto::query()->findOrFail($dati['da_conto_id']);
        $a = Conto::query()->findOrFail($dati['a_conto_id']);
        Gate::authorize('muovi', $da);
        Gate::authorize('muovi', $a);
        $this->accrediti->accredita($da, $a, array_values($dati['incassi']), $dati, (string) $request->user()?->id);

        return redirect()->route('conti.accrediti.index')->with('success', 'Accredito registrato.');
    }

    private function oggi(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
