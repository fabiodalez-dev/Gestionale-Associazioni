<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\VocePreventivo;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\PrimaNotaService;
use App\Support\OraItaliana;
use App\Support\VociRendiconto;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Bilancio preventivo per categoria di prima nota, a confronto con quanto
 * incassato e speso davvero nell'esercizio (l'anno è quello in cui finisce).
 */
class PreventivoController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request, PrimaNotaService $primaNota): View
    {
        $this->authorize('viewAny', VocePreventivo::class);
        $primaNota->seedCategorie((string) session('associazione_id'));

        $anno = $this->anno($request);
        $calendario = CalendarioEsercizi::delTenant();
        // I giroconti fra cassa e banca non sono entrate né uscite
        $giroconti = CategoriaMovimento::query()->where('voce_rendiconto', VociRendiconto::ESCLUSA)->pluck('id');
        $consuntivo = Movimento::query()->delPeriodo(...$calendario->giorni($anno))
            ->where(fn ($q) => $q->whereNull('categoria_id')->orWhereNotIn('categoria_id', $giroconti))
            ->selectRaw('categoria_id, tipo, sum(importo) as totale')->groupBy('categoria_id', 'tipo')->toBase()->get();

        return view('economia.preventivo.index', [
            'anno' => $anno,
            'calendario' => $calendario,
            'categorie' => CategoriaMovimento::query()->whereKeyNot($giroconti)->orderBy('nome')->get()->groupBy('tipo'),
            'voci' => VocePreventivo::query()->where('anno', $anno)->get()->keyBy('categoria_id'),
            // Un movimento può avere un tipo diverso dalla categoria: conta il tipo del movimento
            'consuntivo' => $consuntivo->mapWithKeys(fn ($r) => [$r->tipo.'|'.$r->categoria_id => (float) $r->totale]),
            'conPrecedente' => VocePreventivo::query()->where('anno', $anno - 1)->exists(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorize('create', VocePreventivo::class);

        $dati = $request->validate([
            'importi' => ['required', 'array', 'max:500'],
            'importi.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
        ], [], ['importi.*' => 'importo']);
        $anno = $this->anno($request);
        $categorie = CategoriaMovimento::query()->whereKey(array_keys($dati['importi']))->pluck('id');

        DB::transaction(function () use ($categorie, $dati, $anno): void {
            foreach ($categorie as $id) {
                $importo = $dati['importi'][$id];
                $voce = VocePreventivo::query()->firstOrNew(['anno' => $anno, 'categoria_id' => $id]);
                if ($importo === null) {
                    $voce->exists && $voce->delete();
                } else {
                    $voce->fill(['importo' => $importo])->save();
                }
            }
        });

        return redirect()->route('preventivo.index', ['anno' => $anno])->with('success', 'Preventivo salvato.');
    }

    /** Copia gli importi dell'anno prima nelle categorie ancora vuote. */
    public function copia(Request $request): RedirectResponse
    {
        $this->authorize('create', VocePreventivo::class);

        $anno = $this->anno($request);
        foreach (VocePreventivo::query()->where('anno', $anno - 1)->get() as $voce) {
            VocePreventivo::query()->firstOrCreate(['anno' => $anno, 'categoria_id' => $voce->categoria_id], ['importo' => $voce->importo]);
        }

        return redirect()->route('preventivo.index', ['anno' => $anno])->with('success', 'Importi copiati dal '.CalendarioEsercizi::delTenant()->etichetta($anno - 1).'.');
    }

    private function anno(Request $request): int
    {
        return min(max((int) $request->input('anno', CalendarioEsercizi::delTenant()->corrente()), 2000), OraItaliana::oggi()->year + 5);
    }
}
