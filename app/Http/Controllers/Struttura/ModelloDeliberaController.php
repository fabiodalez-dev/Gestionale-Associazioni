<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Models\ModelloDelibera;
use App\Services\Struttura\ModelliDelibera;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Libreria dei testi di delibera. Permessi delle riunioni. */
class ModelloDeliberaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly ModelliDelibera $modelli) {}

    public function index(): View
    {
        $this->authorize('viewAny', ModelloDelibera::class);

        return view('struttura.riunioni.modelli', ['modelli' => $this->modelli->elenco(), 'segnaposti' => ModelliDelibera::SEGNAPOSTI, 'campione' => $this->campione()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ModelloDelibera::class);

        return $this->salva($request, null, 'Modello aggiunto.');
    }

    public function update(Request $request, string $chiave): RedirectResponse
    {
        $this->authorize('update', $this->campione());

        return $this->salva($request, $chiave, 'Modello salvato.');
    }

    public function destroy(string $chiave): RedirectResponse
    {
        // Rimettere un predefinito è una modifica, togliere un testo proprio un'eliminazione
        $this->authorize($this->modelli->predefinito($chiave) ? 'update' : 'delete', $this->campione());
        $this->modelli->togli($chiave);

        return redirect()->route('modelli-delibera.index')->with('success', 'Fatto.');
    }

    /** I testi sono tutti dell'associazione corrente: il servizio li cerca solo lì. */
    private function campione(): ModelloDelibera
    {
        return new ModelloDelibera(['associazione_id' => (string) session('associazione_id')]);
    }

    private function salva(Request $request, ?string $chiave, string $messaggio): RedirectResponse
    {
        /** @var array{nome: string, testo: string} $dati */
        $dati = $request->validate(['nome' => ['required', 'string', 'max:150'], 'testo' => ['required', 'string', 'max:10000']]);
        $this->modelli->salva((string) session('associazione_id'), $chiave, $dati);

        return redirect()->route('modelli-delibera.index')->with('success', $messaggio);
    }
}
