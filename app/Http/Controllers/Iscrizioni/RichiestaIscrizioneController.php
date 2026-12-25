<?php

namespace App\Http\Controllers\Iscrizioni;

use App\Http\Controllers\Controller;
use App\Http\Requests\Iscrizioni\ApprovaRichiestaIscrizioneRequest;
use App\Http\Requests\Iscrizioni\RifiutaRichiestaIscrizioneRequest;
use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\DocumentoSocio;
use App\Models\FirmaModulo;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Utente;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Iscrizioni\IscrizioneException;
use App\Support\PerimetroSedi;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Pagina admin "Richieste iscrizione" (PIANO-ISCRIZIONI §Admin):
 * richieste pendenti del form pubblico /a/{slug}/iscriviti con i dati
 * inviati espandibili, azioni APPROVA (socio → Attivo, account collegato,
 * tessera opzionale) / RIFIUTA (motivo obbligatorio, socio preiscritto
 * eliminato) e storico delle richieste già gestite.
 *
 * Autorizzazione: RichiestaIscrizionePolicy (soci.view / soci.update).
 * Una richiesta di un altro tenant produce 404 (global scope sul binding).
 */
class RichiestaIscrizioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly ApprovazioneIscrizioneService $approvazioni) {}

    public function index(): View
    {
        $this->authorize('viewAny', RichiestaIscrizione::class);

        $pendenti = RichiestaIscrizione::query()
            ->inAttesa()
            ->with(['account' => fn ($q) => $q->withTrashed(), 'socio', 'sedute' => fn ($q) => $q->whereNull('conclusa_at'), 'sedute.seduta.riunione'])
            ->orderBy('created_at')
            ->get();

        $storico = RichiestaIscrizione::query()
            ->whereIn('stato', [RichiestaIscrizione::STATO_APPROVATA, RichiestaIscrizione::STATO_RIFIUTATA])
            ->with(['account' => fn ($q) => $q->withTrashed(), 'socio', 'gestore', 'ricorsoRiunione'])
            // Prima i ricorsi da decidere
            ->orderByRaw('case when ricorso_chiesto_il is not null and ricorso_esito is null then 0 else 1 end')
            ->orderByDesc('gestita_at')
            ->paginate(25, ['*'], 'storico');

        $associazione = Associazione::query()->find(session('associazione_id'));

        $portaInSeduta = $pendenti->isNotEmpty() && ! PerimetroSedi::limitato() && Gate::allows('gestisci', new RichiestaIscrizione) && Gate::allows('viewAny', Riunione::class);

        return view('iscrizioni.richieste', [
            'pendenti' => $pendenti,
            'storico' => $storico,
            // Nomi dei campi personalizzati per rendere leggibile dati_form
            'nomiCampi' => CampoPersonalizzato::query()->pluck('nome_campo', 'id'),
            'allegati' => $this->allegati($pendenti->pluck('socio_id')->filter()->values()->all()),
            'asdAttiva' => $associazione?->asd()->attiva ?? false,
            'iscrizioni' => $associazione?->iscrizioni(),
            // Direttivi in cui portare le domande: non ancora con una delibera di ammissione
            'portaInSeduta' => $portaInSeduta,
            'direttivi' => ! $portaInSeduta ? collect() : Riunione::query()
                ->where('organo', Riunione::ORGANO_DIRETTIVO)->where('stato', '!=', Riunione::STATO_ANNULLATA)
                ->whereDoesntHave('sedutaAmmissione', fn ($q) => $q->whereNotNull('registrata_at'))
                ->orderByDesc('data_ora')->limit(30)->get()->filter(fn (Riunione $r) => Gate::allows('update', $r)),
            'assemblee' => Riunione::query()->where('stato', Riunione::STATO_PIANIFICATA)->whereIn('organo', array_keys(Riunione::QUORUM_PREDEFINITI))->orderBy('data_ora')->get()->filter(fn (Riunione $r) => Gate::allows('update', $r)),
        ]);
    }

    /**
     * Firma e certificato medico inviati con il modulo (modalità ASD/SSD,
     * fase 5), per socio preiscritto. Il certificato è un dato sanitario:
     * solo per chi vede i documenti del socio.
     *
     * @param  list<string>  $sociIds
     * @return array<string, array{firma: ?FirmaModulo, certificato: ?DocumentoSocio}>
     */
    private function allegati(array $sociIds): array
    {
        if ($sociIds === []) {
            return [];
        }

        $firme = FirmaModulo::query()->whereIn('socio_id', $sociIds)->orderBy('firmata_at')->get()->keyBy('socio_id');
        $certificati = request()->user()?->can('viewAny', DocumentoSocio::class)
            ? DocumentoSocio::query()->whereIn('socio_id', $sociIds)
                ->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)
                ->orderBy('created_at')->get()->keyBy('socio_id')
            : collect();

        $allegati = [];
        foreach ($sociIds as $socioId) {
            $allegati[$socioId] = ['firma' => $firme->get($socioId), 'certificato' => $certificati->get($socioId)];
        }

        return $allegati;
    }

    public function approva(ApprovaRichiestaIscrizioneRequest $request, RichiestaIscrizione $richiesta): RedirectResponse
    {
        $this->authorize('gestisci', $richiesta);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $this->approvazioni->approva(
                $richiesta,
                $utente,
                $request->boolean('genera_tessera'),
                $request->validated('delibera_numero'),
                $request->validated('delibera_data'),
                $request->boolean('genera_quota', true),
            );
        } catch (IscrizioneException $e) {
            return redirect()
                ->route('richieste-iscrizione.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('richieste-iscrizione.index')
            ->with('success', 'Richiesta approvata: il socio è ora attivo e collegato all\'account.'
                .($request->boolean('genera_tessera') ? ' Tessera generata.' : '')
                .($request->boolean('genera_quota', true) ? ' Quota associativa dell\'anno creata (se configurata).' : ''));
    }

    public function rifiuta(RifiutaRichiestaIscrizioneRequest $request, RichiestaIscrizione $richiesta): RedirectResponse
    {
        $this->authorize('gestisci', $richiesta);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $this->approvazioni->rifiuta($richiesta, $utente, (string) $request->validated('motivo'));
        } catch (IscrizioneException $e) {
            return redirect()
                ->route('richieste-iscrizione.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('richieste-iscrizione.index')
            ->with('success', 'Richiesta rifiutata: il richiedente riceverà il motivo via email.');
    }
}
