<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Http\Requests\Economia\SalvaCategoriaMovimentoRequest;
use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Services\Economia\PrimaNotaService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Categorie della prima nota con natura e IVA (modalità ASD/SSD, issue
 * #83): elenco con creazione e modifica, natura istituzionale o
 * commerciale, aliquota o codice di esenzione, IVA detraibile delle uscite.
 *
 * Le categorie dei movimenti automatici (quote, corsi, eventi, donazioni,
 * compensi) non cambiano nome né tipo e non si eliminano; una categoria
 * con movimenti non si elimina, per non lasciarli senza categoria.
 * Cambiare l'IVA di una categoria non tocca i movimenti già registrati.
 */
class CategoriaMovimentoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(protected PrimaNotaService $primaNota) {}

    public function index(): View
    {
        $this->authorize('viewAny', CategoriaMovimento::class);

        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));
        $this->primaNota->seedCategorie($associazione->id);

        return view('economia.categorie.index', [
            'associazione' => $associazione,
            'aliquotaPredefinita' => $associazione->asdFisco()->aliquota_iva_default,
            'categorie' => CategoriaMovimento::query()
                ->withCount('movimenti')
                ->orderBy('tipo')
                ->orderBy('nome')
                ->get(),
        ]);
    }

    public function store(SalvaCategoriaMovimentoRequest $request): RedirectResponse
    {
        $this->authorize('create', CategoriaMovimento::class);

        CategoriaMovimento::create($request->validated() + ['natura_scelta' => true]);

        return redirect()->route('categorie-movimento.index')
            ->with('success', 'Categoria creata.');
    }

    public function update(SalvaCategoriaMovimentoRequest $request, CategoriaMovimento $categoria): RedirectResponse
    {
        $this->authorize('update', $categoria);

        $categoria->update($request->validated() + ['natura_scelta' => true]);

        return redirect()->route('categorie-movimento.index')
            ->with('success', 'Categoria aggiornata. I movimenti già registrati mantengono l\'IVA con cui sono stati salvati.');
    }

    public function destroy(CategoriaMovimento $categoria): RedirectResponse
    {
        $this->authorize('delete', $categoria);

        if ($categoria->isAutomatica()) {
            return redirect()->route('categorie-movimento.index')
                ->with('error', 'Questa categoria è usata dai movimenti automatici e non si può eliminare.');
        }

        // Senza scope: conta anche i movimenti delle sedi fuori dal perimetro dell'utente
        if ($categoria->movimenti()->withoutGlobalScopes()->exists()) {
            return redirect()->route('categorie-movimento.index')
                ->with('error', 'La categoria ha movimenti registrati e non si può eliminare.');
        }

        if ($categoria->ricorrenti()->withoutGlobalScopes()->exists()) {
            return redirect()->route('categorie-movimento.index')
                ->with('error', 'La categoria è usata da un movimento ricorrente e non si può eliminare.');
        }

        $categoria->delete();

        return redirect()->route('categorie-movimento.index')
            ->with('success', 'Categoria eliminata.');
    }
}
