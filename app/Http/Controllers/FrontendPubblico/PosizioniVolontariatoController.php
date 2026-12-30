<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Http\Requests\FrontendPubblico\CandidaturaVolontarioRequest;
use App\Models\Associazione;
use App\Models\Mansione;
use App\Services\Privacy\Conservazione;
use App\Services\VolontariTurni\CandidatureVolontari;
use App\Support\PaginaIncorporata;
use App\Support\RitornoSito;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\View\View;

/** «Diventa volontario»: posizioni che l'associazione ha messo sul sito e modulo per candidarsi. */
class PosizioniVolontariatoController extends Controller
{
    public function index(Request $request, Associazione $associazione): View
    {
        $posizioni = $this->posizioni($associazione)->orderBy('nome')->get();
        // Nel sito dell'associazione una frase, non una pagina di errore
        abort_if($posizioni->isEmpty() && PaginaIncorporata::origine($request) === null, 404);

        return view('pubblico.volontariato.index', [
            'associazione' => $associazione,
            'posizioni' => $posizioni,
            // Dopo la candidatura si può tornare alla pagina del sito da cui si è partiti
            'sito' => PaginaIncorporata::origine($request) === null ? RitornoSito::richiesto($associazione, $request->query('ritorno')) : null,
        ]);
    }

    public function show(Request $request, Associazione $associazione, string $mansione, Conservazione $conservazione): View
    {
        return view('pubblico.volontariato.show', [
            'associazione' => $associazione,
            'posizione' => $this->posizioni($associazione)->findOrFail($mansione),
            'sito' => RitornoSito::richiesto($associazione, $request->query('ritorno')),
            'mesi' => $conservazione->regole($associazione->id)['candidature_volontari'] ?? null,
        ]);
    }

    public function store(CandidaturaVolontarioRequest $request, Associazione $associazione, string $mansione, CandidatureVolontari $candidature): RedirectResponse
    {
        $candidature->ricevi($this->posizioni($associazione)->findOrFail($mansione), Arr::except($request->validated(), 'privacy'));

        // Sempre la stessa risposta: non si dice a chi scrive se quella persona è già socia o già candidata
        return redirect()->route('pubblico.volontariato.index', array_filter(['associazione' => $associazione->slug, 'ritorno' => RitornoSito::richiesto($associazione, $request->input('ritorno'))]))
            ->with('success', __('Grazie! Abbiamo ricevuto la tua candidatura: ti contatteremo noi.'));
    }

    /** @return Builder<Mansione> */
    private function posizioni(Associazione $associazione): Builder
    {
        // Chi è entrato nel gestionale di un'altra associazione vede comunque la pagina
        return Mansione::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->where('pubblica', true)
            ->with(['sede' => fn ($q) => $q->withoutGlobalScopes()]);
    }
}
