<?php

namespace App\Http\Controllers\Iscrizioni;

use App\Http\Controllers\Concerns\AvvisaGiornoChiuso;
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
use App\Services\ApiV1\AzioniEsterne;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Iscrizioni\DomandeCartacee;
use App\Services\Iscrizioni\IscrizioneException;
use App\Support\PerimetroSedi;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
    use AvvisaGiornoChiuso;

    public function __construct(private readonly ApprovazioneIscrizioneService $approvazioni, private readonly DomandeCartacee $cartacee) {}

    public function index(): View
    {
        $this->authorize('viewAny', RichiestaIscrizione::class);

        $pendenti = RichiestaIscrizione::query()
            ->inAttesa()
            ->with(['account' => fn ($q) => $q->withTrashed(), 'socio', 'sedute' => fn ($q) => $q->whereNull('conclusa_at'), 'sedute.seduta.riunione'])
            ->perDataDomanda()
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
            'azioniEsterne' => app(AzioniEsterne::class)->disponibili('iscrizione'),
            // Nomi dei campi personalizzati per rendere leggibile dati_form
            'nomiCampi' => CampoPersonalizzato::query()->pluck('nome_campo', 'id'),
            'allegati' => $this->allegati($pendenti->pluck('socio_id')->filter()->values()->all()),
            'asdAttiva' => $associazione?->asd()->attiva ?? false,
            'iscrizioni' => $associazione?->iscrizioni(),
            // Direttivi in cui portare le domande: non ancora con una delibera di ammissione
            'portaInSeduta' => $portaInSeduta,
            'schedeSenzaDomanda' => Gate::allows('gestisci', new RichiestaIscrizione) ? $this->cartacee->schede()->with('tipoSocio')->orderBy('cognome')->orderBy('nome')->limit(200)->get() : collect(),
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
                $request->annoTesseramento(),
                $request->validated('quota_scadenza'),
            );
        } catch (IscrizioneException $e) {
            return redirect()
                ->route('richieste-iscrizione.index')
                ->with('error', $e->getMessage());
        }

        $scadenza = $request->validated('quota_scadenza');

        return $this->avvisaSeGiornoChiuso(redirect()
            ->route('richieste-iscrizione.index')
            ->with('success', 'Richiesta approvata: il socio è ora attivo e collegato all\'account.'
                .($request->boolean('genera_tessera') ? ' Tessera generata.' : '')
                .($request->boolean('genera_quota', true) ? ' Quota associativa dell\'anno creata (se configurata).' : '')),
            $scadenza === null ? null : Carbon::parse($scadenza), $richiesta->fresh()?->socio?->sede_id, $richiesta->associazione_id);
    }

    public function rifiuta(RifiutaRichiestaIscrizioneRequest $request, RichiestaIscrizione $richiesta): RedirectResponse
    {
        $this->authorize('gestisci', $richiesta);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $richiesta = $this->approvazioni->rifiuta($richiesta, $utente, (string) $request->validated('motivo'), $request->boolean('conserva'));
        } catch (IscrizioneException $e) {
            return redirect()
                ->route('richieste-iscrizione.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('richieste-iscrizione.index')
            ->with('success', $richiesta->esitoDaComunicare()
                ? 'Domanda rifiutata. Non c\'è un\'email: comunica tu l\'esito e il motivo'.($richiesta->ricorso_entro === null ? '.' : ', e che può fare ricorso entro il '.$richiesta->ricorso_entro->format('d/m/Y').'.')
                : 'Richiesta rifiutata: il richiedente riceverà il motivo via email.');
    }

    /** Domande su carta (#260): una data per ogni scheda «In Attesa» che ne ha presentata una. */
    public function cartacee(Request $request): RedirectResponse
    {
        $this->authorize('gestisci', new RichiestaIscrizione);
        $dati = $request->validate([
            'date' => ['required', 'array', 'max:500'],
            'date.*' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
        ], [
            'date.*.date_format' => 'Scrivi la data che c\'è sulla domanda.',
            'date.*.after' => 'Controlla la data della domanda.',
            'date.*.before_or_equal' => 'La data della domanda non può essere futura.',
        ]);
        /** @var Utente $utente */
        $utente = $request->user();
        $numero = $this->cartacee->registra(array_filter($dati['date']), $utente);
        $risposta = redirect()->route('richieste-iscrizione.index');

        return match ($numero) {
            0 => $risposta->with('error', 'Nessuna domanda registrata: scrivi la data accanto a chi l\'ha presentata.'),
            1 => $risposta->with('success', 'Domanda registrata: ora puoi portarla in seduta o deciderla.'),
            default => $risposta->with('success', "{$numero} domande registrate: ora puoi portarle in seduta o deciderle."),
        };
    }

    public function togliCartacea(RichiestaIscrizione $richiesta): RedirectResponse
    {
        $this->authorize('gestisci', $richiesta);
        $risposta = redirect()->route('richieste-iscrizione.index');

        return $this->cartacee->togli($richiesta)
            ? $risposta->with('success', 'Domanda tolta: la scheda resta «In Attesa».')
            : $risposta->with('error', 'Si toglie solo una domanda su carta ancora da decidere e non portata in seduta.');
    }
}
