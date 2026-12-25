<?php

namespace App\Http\Controllers\Economia;

use App\Exports\Economia\PrevisioneCassaExport;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Bando;
use App\Models\CompensoIstruttore;
use App\Models\Conto;
use App\Models\Quota;
use App\Models\VocePreventivo;
use App\Services\Economia\PrevisioneCassa;
use App\Settings\PrevisioneCassaSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Previsione di cassa dei prossimi mesi. Riguarda tutta l'associazione: come
 * il preventivo, non la vede chi è limitato a una sede.
 */
class PrevisioneCassaController extends Controller
{
    public function __construct(private readonly PrevisioneCassa $previsione) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', VocePreventivo::class);
        $mesi = $this->mesi($request);

        return view('economia.previsione.index', [
            'mesi' => $mesi,
            'soglia' => $this->associazione()->impostazioni(PrevisioneCassaSettings::class)->soglia,
            'riservate' => $this->riservate(),
            'previsione' => $this->previsione->calcola($mesi, $this->riservate()),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('viewAny', VocePreventivo::class);

        return Excel::download(
            new PrevisioneCassaExport($this->previsione->calcola($this->mesi($request), $this->riservate())),
            'previsione-cassa-'.now('Europe/Rome')->format('Y-m-d').'.xlsx',
        );
    }

    public function soglia(Request $request): RedirectResponse
    {
        Gate::authorize('create', Conto::class);
        $dati = $request->validate(['soglia' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999']]);
        $this->associazione()->impostazioni(PrevisioneCassaSettings::class)->aggiorna($dati);

        return redirect()->route('previsione-cassa.index', ['mesi' => $this->mesi($request)])->with('success', 'Soglia salvata.');
    }

    /** @return list<string> fonti di cui mostrare solo il totale */
    private function riservate(): array
    {
        return [
            ...(Gate::allows('viewAny', Quota::class) ? [] : PrevisioneCassa::CON_NOMI),
            ...(Gate::allows('viewAny', Bando::class) ? [] : ['bandi']),
            ...(Gate::allows('viewAny', CompensoIstruttore::class) ? [] : ['compensi']),
        ];
    }

    private function mesi(Request $request): int
    {
        $mesi = $request->integer('mesi');

        return in_array($mesi, PrevisioneCassa::PERIODI, true) ? $mesi : 6;
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
