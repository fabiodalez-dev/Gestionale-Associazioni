<?php

namespace App\Http\Controllers\Registro;

use App\Http\Controllers\Controller;
use App\Http\Requests\Registro\StoreCessazioneRequest;
use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\RichiestaRecesso;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\Registro\CessazioneNonAmmessaException;
use App\Services\Registro\CessazioneService;
use App\Services\VolontariTurni\RegistroVolontari;
use App\Settings\RecessoSettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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

    public function __construct(private readonly CessazioneService $cessazioni, private readonly RegistroVolontari $registro) {}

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
            ->get(['id', 'nome', 'cognome', 'numero_socio', 'stato', 'codice_fiscale']);

        $richieste = RichiestaRecesso::query()->aperte()->whereHas('socio')->with('socio')->orderBy('confermata_at')->get();

        return view('registro.cessazioni.index', [
            'cessazioni' => $cessazioni,
            'sociCessabili' => $sociCessabili,
            'tipi' => Cessazione::TIPI,
            // Per questi la spunta del registro dei volontari è già messa
            'chiudonoRegistro' => [Cessazione::TIPO_ESPULSIONE, Cessazione::TIPO_DECESSO],
            'nelRegistro' => $this->modificaRegistro($request) ? $this->registro->conRigaAperta($sociCessabili) : [],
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

        // Chi non può modificare il registro non lo tocca nemmeno da qui
        $aperta = $this->modificaRegistro($request) && $this->registro->aperte($socio)->exists();
        $chiudi = $aperta && $request->boolean('chiudi_registro');

        try {
            $this->cessazioni->registra($socio, $utente, [
                'tipo' => (string) $request->validated('tipo'),
                'data' => (string) $request->validated('data'),
                'motivo' => $request->validated('motivo'),
                'delibera_numero' => $request->validated('delibera_numero'),
                'delibera_data' => $request->validated('delibera_data'),
                'recesso_id' => $request->validated('recesso_id'),
                'chiudi_registro' => $chiudi,
            ]);
        } catch (CessazioneNonAmmessaException $e) {
            return redirect()->route('cessazioni.index')->with('error', $e->getMessage());
        }

        return redirect()
            ->route('cessazioni.index')
            ->with('success', "Cessazione di {$socio->nome_completo} registrata: stato aggiornato e tessere attive annullate.")
            ->with('warning', match (true) {
                ! $aperta => null,
                $chiudi => 'Chiusa anche l\'iscrizione nel registro dei volontari: comunicalo alla compagnia di assicurazione.',
                default => 'È ancora in attività nel registro dei volontari: se ha smesso, scrivi lì la fine e avvisa la compagnia.',
            });
    }

    /** Il registro è di tutta l'associazione: chi vede una sola sede registra la cessazione, ma non lo tocca. */
    private function modificaRegistro(Request $request): bool
    {
        return Gate::allows('update', new VolontarioRegistro(['associazione_id' => session('associazione_id') ?? $request->user()?->associazione_id]));
    }
}
