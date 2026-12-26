<?php

namespace App\Http\Controllers\Registro;

use App\Http\Controllers\Controller;
use App\Http\Requests\Registro\StoreCessazioneRequest;
use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\RichiestaRecesso;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Registro\CessazioneNonAmmessaException;
use App\Services\Registro\CessazioneService;
use App\Settings\RecessoSettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Cessazioni formali (f.15 del piano vita sociale): registro append-only
 * delle dimissioni/decadenze/espulsioni/decessi. La registrazione è
 * l'azione "Cessazione" sul socio: aggiorna lo stato, annulla le tessere
 * attive e scrive cessazioni + storico (alimenta il libro soci, f.13).
 */
class CessazioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly CessazioneService $cessazioni) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Cessazione::class);

        $cessazioni = Cessazione::query()
            ->with(['socio' => fn ($q) => $q->withTrashed(), 'registrataDa'])
            ->orderByDesc('data')
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        // Soci per cui è registrabile una cessazione (modale "Registra cessazione")
        $sociCessabili = CessazioneService::registrabili(Socio::query())
            ->orderBy('cognome')
            ->orderBy('nome')
            ->get(['id', 'nome', 'cognome', 'numero_socio', 'stato']);

        $richieste = RichiestaRecesso::query()->aperte()->whereHas('socio')->with('socio')->orderBy('confermata_at')->get();

        return view('registro.cessazioni.index', [
            'cessazioni' => $cessazioni,
            'sociCessabili' => $sociCessabili,
            'tipi' => Cessazione::TIPI,
            'richieste' => $richieste,
            'autoriNonValidi' => $richieste->reject(fn (RichiestaRecesso $r): bool => $r->autoreValido())->modelKeys(),
            'recesso' => $richieste->firstWhere('id', $request->query('recesso')),
            'recessoOnline' => Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id)->impostazioni(RecessoSettings::class),
        ]);
    }

    public function store(StoreCessazioneRequest $request): RedirectResponse
    {
        $this->authorize('create', Cessazione::class);

        /** @var Socio $socio */
        $socio = Socio::query()->findOrFail($request->validated('socio_id'));

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $this->cessazioni->registra($socio, $utente, [
                'tipo' => (string) $request->validated('tipo'),
                'data' => (string) $request->validated('data'),
                'motivo' => $request->validated('motivo'),
                'delibera_numero' => $request->validated('delibera_numero'),
                'delibera_data' => $request->validated('delibera_data'),
                'recesso_id' => $request->validated('recesso_id'),
            ]);
        } catch (CessazioneNonAmmessaException $e) {
            return redirect()->route('cessazioni.index')->with('error', $e->getMessage());
        }

        return redirect()
            ->route('cessazioni.index')
            ->with('success', "Cessazione di {$socio->nome_completo} registrata: stato aggiornato e tessere attive annullate.");
    }
}
