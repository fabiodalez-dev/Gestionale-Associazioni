<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Http\Requests\Economia\SalvaCategoriaMovimentoRequest;
use App\Models\CategoriaMovimento;
use App\Services\Economia\PrimaNotaService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Categorie della prima nota (#114): elenco con creazione e modifica in un
 * modale, natura istituzionale o commerciale con aliquota IVA o codice di
 * esenzione e IVA detraibile per le uscite.
 *
 * Le categorie dei movimenti automatici (quote, eventi, donazioni) non
 * cambiano nome né tipo e non si eliminano; una categoria con movimenti non
 * si elimina, per non lasciarli senza categoria.
 */
class CategoriaMovimentoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(protected PrimaNotaService $primaNota) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', CategoriaMovimento::class);

        $tenantId = (string) (session('associazione_id') ?? $request->user()?->associazione_id);

        if ($tenantId !== '') {
            $this->primaNota->seedCategorie($tenantId);
        }

        return view('economia.categorie.index', [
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

        CategoriaMovimento::create($request->validated());

        return redirect()->route('categorie-movimento.index')
            ->with('success', 'Categoria creata.');
    }

    public function update(SalvaCategoriaMovimentoRequest $request, CategoriaMovimento $categoria): RedirectResponse
    {
        $this->authorize('update', $categoria);

        $categoria->update($request->validated());

        return redirect()->route('categorie-movimento.index')
            ->with('success', 'Categoria aggiornata. I movimenti già registrati mantengono i dati fiscali con cui sono stati salvati.');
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

        $categoria->delete();

        return redirect()->route('categorie-movimento.index')
            ->with('success', 'Categoria eliminata.');
    }
}
