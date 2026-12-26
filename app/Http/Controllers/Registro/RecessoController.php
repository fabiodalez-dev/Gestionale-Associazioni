<?php

namespace App\Http\Controllers\Registro;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RichiestaRecesso;
use App\Services\Registro\RecessoOnline;
use App\Settings\RecessoSettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Dimissioni online nella pagina Cessazioni: testi e richieste ritirate a voce. */
class RecessoController extends Controller
{
    use AuthorizesRequests;

    public function impostazioni(Request $request): RedirectResponse
    {
        $this->authorize('impostazioni', RichiestaRecesso::class);
        $dati = $request->validateWithBag('recesso', [
            'attivo' => ['nullable', 'boolean'],
            'testo' => ['nullable', 'required_if_accepted:attivo', 'string', 'max:5000'],
            'regola_data' => ['nullable', 'string', 'max:1000'],
        ], ['testo.required_if_accepted' => 'Scrivi il testo per chi vuole lasciare l\'associazione prima di accendere la funzione.']);
        Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id)
            ->impostazioni(RecessoSettings::class)->aggiorna(['attivo' => $request->boolean('attivo'), 'testo' => $dati['testo'] ?? null, 'regola_data' => $dati['regola_data'] ?? null]);

        return redirect()->route('cessazioni.index')->with('success', 'Impostazioni salvate.');
    }

    public function ritirata(Request $request, RichiestaRecesso $richiesta, RecessoOnline $recesso): RedirectResponse
    {
        $this->authorize('update', $richiesta);
        $fatto = $recesso->ritira($richiesta, $request->user());

        return redirect()->route('cessazioni.index')->with($fatto ? 'success' : 'warning', $fatto ? 'Richiesta segnata come ritirata.' : 'La richiesta è già chiusa.');
    }
}
