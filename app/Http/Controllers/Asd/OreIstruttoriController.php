<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\ModificaOraIstruttoreRequest;
use App\Http\Requests\Asd\OraIstruttoreRequest;
use App\Http\Requests\Asd\RegistraLezioniIstruttoreRequest;
use App\Models\Istruttore;
use App\Models\OraIstruttore;
use App\Models\Utente;
use App\Services\Asd\OreIstruttoriService;
use App\Support\ParolaDocente;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

/**
 * Ore degli istruttori (modalità ASD/SSD, issue #83, fase 4): lezioni
 * svolte registrate dalla scheda dell'istruttore, ore manuali, modifica ed
 * eliminazione delle ore non liquidate.
 */
class OreIstruttoriController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly OreIstruttoriService $ore) {}

    public function registraLezioni(RegistraLezioniIstruttoreRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('create', OraIstruttore::class);
        $this->authorize('view', $istruttore);

        /** @var list<string> $ids */
        $ids = array_values(array_map('strval', (array) $request->validated('lezioni')));
        $n = $this->ore->registraLezioni($istruttore, $ids, $this->operatore());

        return redirect()->route('istruttori.show', $istruttore)->with('success', match ($n) {
            0 => ParolaDocente::in('Nessuna lezione registrata: erano già registrate o non sono dell\'istruttore.'),
            1 => 'Registrata 1 lezione.',
            default => "Registrate {$n} lezioni.",
        });
    }

    public function store(OraIstruttoreRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('create', OraIstruttore::class);
        $this->authorize('view', $istruttore);

        $importo = $request->validated('importo');
        $this->ore->registraManuale(
            $istruttore,
            Carbon::parse((string) $request->validated('data')),
            (float) $request->validated('ore'),
            $request->validated('corso_id'),
            $importo !== null ? (float) $importo : null,
            $request->validated('note'),
            $this->operatore(),
        );

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Ore registrate.');
    }

    public function update(ModificaOraIstruttoreRequest $request, Istruttore $istruttore, OraIstruttore $ora): RedirectResponse
    {
        abort_unless($ora->istruttore_id === $istruttore->id, 404);
        $this->authorize('update', $ora);

        $data = $request->validated('data');
        $importo = $request->validated('importo');
        $this->ore->modifica(
            $ora,
            $data !== null ? Carbon::parse((string) $data) : null,
            (float) $request->validated('ore'),
            $request->validated('corso_id'),
            $importo !== null ? (float) $importo : null,
            $request->validated('note'),
        );

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Ore aggiornate.');
    }

    public function destroy(Istruttore $istruttore, OraIstruttore $ora): RedirectResponse
    {
        abort_unless($ora->istruttore_id === $istruttore->id, 404);
        $this->authorize('delete', $ora);

        $this->ore->elimina($ora);

        return redirect()->route('istruttori.show', $istruttore)->with('success', 'Ore eliminate.');
    }

    private function operatore(): ?Utente
    {
        $utente = auth()->user();

        return $utente instanceof Utente ? $utente : null;
    }
}
