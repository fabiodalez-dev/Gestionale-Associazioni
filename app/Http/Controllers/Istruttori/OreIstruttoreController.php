<?php

namespace App\Http\Controllers\Istruttori;

use App\Http\Controllers\Controller;
use App\Http\Requests\Istruttori\OreIstruttoreRequest;
use App\Models\Istruttore;
use App\Models\OreIstruttore;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Registro delle ore di un istruttore (#103). Il compenso della riga è
 * ore × tariffa applicata; la tariffa resta sulla riga, quindi cambiare la
 * tariffa dell'istruttore vale solo per le ore registrate dopo.
 * Autorizzazione: IstruttorePolicy::registraOre (istruttori.update) per
 * inserire e correggere, IstruttorePolicy::eliminaOre (istruttori.delete)
 * per eliminare. L'inserimento blocca la riga dell'istruttore, come
 * IstruttoreController::destroy, così un'eliminazione concorrente non
 * porta via con la cascata le ore appena registrate.
 */
class OreIstruttoreController extends Controller
{
    use AuthorizesRequests;

    public function store(OreIstruttoreRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('registraOre', $istruttore);

        DB::transaction(function () use ($request, $istruttore) {
            // Se l'istruttore è stato eliminato nel frattempo: 404
            $bloccato = Istruttore::query()->whereKey($istruttore->getKey())->lockForUpdate()->firstOrFail();

            $bloccato->ore()->create([
                ...$request->datiRiga((string) $bloccato->tariffa_oraria),
                'associazione_id' => $bloccato->associazione_id,
            ]);
        });

        return $this->torna($istruttore, $request->date('data')?->year, 'Ore registrate.');
    }

    public function update(OreIstruttoreRequest $request, Istruttore $istruttore, OreIstruttore $ore): RedirectResponse
    {
        $this->authorize('registraOre', $istruttore);
        abort_unless($ore->istruttore_id === $istruttore->id, 404);

        // Tariffa vuota in modifica: resta quella già applicata alla riga
        $ore->update($request->datiRiga((string) $ore->tariffa_oraria));

        return $this->torna($istruttore, $ore->data->year, 'Riga del registro aggiornata.');
    }

    public function destroy(Istruttore $istruttore, OreIstruttore $ore): RedirectResponse
    {
        $this->authorize('eliminaOre', $istruttore);
        abort_unless($ore->istruttore_id === $istruttore->id, 404);

        $anno = $ore->data->year;
        $ore->delete();

        return $this->torna($istruttore, $anno, 'Riga del registro eliminata.');
    }

    private function torna(Istruttore $istruttore, ?int $anno, string $messaggio): RedirectResponse
    {
        return redirect()
            ->route('istruttori.show', ['istruttore' => $istruttore, 'anno' => $anno ?? now()->year])
            ->with('success', $messaggio);
    }
}
