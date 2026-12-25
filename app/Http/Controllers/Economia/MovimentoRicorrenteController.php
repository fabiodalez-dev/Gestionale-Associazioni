<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Http\Requests\Economia\SalvaMovimentoRicorrenteRequest;
use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Conto;
use App\Models\MovimentoRicorrente;
use App\Models\Progetto;
use App\Services\Economia\MovimentiRicorrenti;
use App\Services\Economia\PrimaNotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Elenco dei movimenti che si ripetono. Le singole date si registrano dalla prima nota. */
class MovimentoRicorrenteController extends Controller
{
    public function __construct(private readonly MovimentiRicorrenti $ricorrenti) {}

    public function index(PrimaNotaService $primaNota): View
    {
        Gate::authorize('viewAny', MovimentoRicorrente::class);
        $primaNota->seedCategorie((string) session('associazione_id'));

        return view('economia.ricorrenti.index', [
            'voci' => MovimentoRicorrente::query()->with(['categoria', 'conto', 'sede'])
                ->withCount(['proposte as da_registrare' => fn ($q) => $q->daRegistrare()])
                ->orderByDesc('attivo')->orderBy('prossima')->orderBy('descrizione')->paginate(25),
        ] + $this->scelte());
    }

    public function store(SalvaMovimentoRicorrenteRequest $request): RedirectResponse
    {
        Gate::authorize('create', MovimentoRicorrente::class);
        $voce = MovimentoRicorrente::query()->create(['associazione_id' => session('associazione_id')] + $request->dati());

        return redirect()->route('movimenti-ricorrenti.index')->with('success', 'Movimento ricorrente aggiunto.'.$this->preparaOggi($voce));
    }

    public function edit(MovimentoRicorrente $ricorrente): View
    {
        Gate::authorize('update', $ricorrente);

        return view('economia.ricorrenti.edit', ['voce' => $ricorrente] + $this->scelte());
    }

    public function update(SalvaMovimentoRicorrenteRequest $request, MovimentoRicorrente $ricorrente): RedirectResponse
    {
        Gate::authorize('update', $ricorrente);
        $dati = $request->dati($ricorrente);
        if ($ricorrente->conto_id !== null && $ricorrente->conto === null) {
            // Conto di un'altra sede, che chi modifica non vede: resta quello
            unset($dati['conto_id']);
        }
        $ricorrente->update($dati);

        return redirect()->route('movimenti-ricorrenti.index')->with('success', 'Movimento ricorrente salvato.'.$this->preparaOggi($ricorrente));
    }

    public function destroy(MovimentoRicorrente $ricorrente): RedirectResponse
    {
        Gate::authorize('delete', $ricorrente);
        $ricorrente->delete();

        return redirect()->route('movimenti-ricorrenti.index')->with('success', 'Movimento ricorrente eliminato. Quelli già registrati restano in prima nota.');
    }

    /** Una data di oggi o già passata compare subito, senza aspettare domani mattina. */
    private function preparaOggi(MovimentoRicorrente $voce): string
    {
        $fatte = $this->ricorrenti->preparaVoce($voce->id);

        return match (true) {
            $fatte['proposte'] === 0 => '',
            $fatte['registrate'] === $fatte['proposte'] => ' La data già arrivata è in prima nota.',
            default => ' La data già arrivata è da registrare in prima nota.',
        };
    }

    /** @return array<string, mixed> */
    private function scelte(): array
    {
        return [
            'categorie' => CategoriaMovimento::query()->orderBy('nome')->get(['id', 'nome', 'tipo']),
            'conti' => Conto::query()->orderBy('nome')->get(['id', 'nome', 'attivo']),
            'progetti' => Progetto::query()->orderBy('nome')->get(['id', 'nome']),
            'asdAttiva' => Associazione::query()->find(session('associazione_id'))?->asd()->attiva ?? false,
        ];
    }
}
