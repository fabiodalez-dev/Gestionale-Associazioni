<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\CarnetRequest;
use App\Http\Requests\Asd\RettificaCarnetRequest;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Asd\QuoteAttivitaSportive;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Carnet di ingressi (modalità ASD/SSD, issue #83): elenco, scheda con i
 * movimenti, acquisto dalla scheda del socio, storno di un ingresso,
 * rettifica e annullo. Permessi del modulo corsi (CarnetPolicy).
 */
class CarnetController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly CarnetService $carnet) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Carnet::class);

        $stato = (string) $request->query('stato', Carnet::STATO_ATTIVO);
        $cerca = trim((string) $request->query('cerca', ''));

        $carnet = Carnet::query()
            ->join('soci', 'soci.id', '=', 'carnet.socio_id')
            ->whereNull('soci.deleted_at')
            ->when(array_key_exists($stato, Carnet::STATI), fn (Builder $q) => $q->where('carnet.stato', $stato))
            ->when($cerca !== '', function (Builder $q) use ($cerca): void {
                foreach (preg_split('/\s+/', $cerca) ?: [] as $parola) {
                    $like = '%'.addcslashes($parola, '%_\\').'%';
                    $q->where(fn (Builder $w) => $w->where('soci.cognome', 'like', $like)
                        ->orWhere('soci.nome', 'like', $like)
                        ->orWhere('soci.numero_socio', 'like', $like)
                        ->orWhere('carnet.nome', 'like', $like));
                }
            })
            ->select('carnet.*')
            ->with(['socio:id,nome,cognome,numero_socio', 'corso:id,nome'])
            ->orderBy('soci.cognome')
            ->orderBy('soci.nome')
            ->paginate(50)
            ->withQueryString();

        return view('asd.carnet.index', [
            'carnet' => $carnet,
            'stato' => $stato,
            'cerca' => $cerca,
        ]);
    }

    public function show(Carnet $carnet): View
    {
        $this->authorize('view', $carnet);

        return view('asd.carnet.show', [
            'carnet' => $carnet->load(['socio:id,nome,cognome,numero_socio', 'corso:id,nome', 'quota']),
            'movimenti' => $carnet->movimenti()
                ->with(['evento:id,titolo,data_evento', 'operatore:id,nome,cognome', 'storno:id,storno_di_id'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function store(CarnetRequest $request, Socio $socio): RedirectResponse
    {
        $this->authorize('view', $socio);
        $this->authorize('create', Carnet::class);

        /** @var PianoAbbonamento $piano */
        $piano = PianoAbbonamento::query()->findOrFail($request->validated('piano_id'));
        /** @var Utente $operatore */
        $operatore = $request->user();

        $carnet = $this->carnet->acquista(
            $socio,
            $piano,
            filled($request->validated('data_acquisto')) ? Carbon::parse((string) $request->validated('data_acquisto')) : null,
            $request->boolean('genera_quota', true),
            $operatore,
        );

        return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'sport'])
            ->with('success', "Carnet «{$carnet->nome}» registrato: {$carnet->ingressi_residui} ingressi.");
    }

    public function rettifica(RettificaCarnetRequest $request, Carnet $carnet): RedirectResponse
    {
        $this->authorize('update', $carnet);
        /** @var Utente $operatore */
        $operatore = $request->user();

        $this->carnet->rettifica($carnet, (int) $request->validated('quantita'), (string) $request->validated('nota'), $operatore);

        return redirect()->route('carnet.show', $carnet)->with('success', 'Ingressi rettificati.');
    }

    public function storno(Request $request, Carnet $carnet, CarnetMovimento $movimento): RedirectResponse
    {
        abort_unless($movimento->carnet_id === $carnet->id, 404);
        $this->authorize('update', $carnet);
        /** @var Utente $operatore */
        $operatore = $request->user();

        $storno = $this->carnet->storna($movimento, $operatore, 'Ingresso restituito');

        return redirect()->route('carnet.show', $carnet)->with('success', $storno->wasRecentlyCreated
            ? 'Ingresso restituito al carnet.'
            : 'Ingresso già restituito.');
    }

    public function annulla(Carnet $carnet): RedirectResponse
    {
        $this->authorize('delete', $carnet);

        $eliminate = $this->carnet->annulla($carnet);

        $quota = $eliminate === 0 && $carnet->quota_id !== null
            ? Quota::query()->withoutGlobalScopes()->find($carnet->quota_id)
            : null;
        $usati = $quota !== null && QuoteAttivitaSportive::nonPagata($quota) ? $this->carnet->ingressiUsati($carnet) : 0;
        $nota = match (true) {
            $eliminate > 0 => ' La quota non ancora pagata è stata eliminata.',
            $usati > 0 => ' La quota resta da pagare: '.($usati === 1 ? '1 ingresso è già stato usato.' : "{$usati} ingressi sono già stati usati."),
            default => '',
        };

        return redirect()->route('carnet.show', $carnet)->with('success', 'Carnet annullato: non scala più ingressi.'.$nota);
    }
}
