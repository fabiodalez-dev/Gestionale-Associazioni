<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiV1Responses;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Models\Associazione;
use App\Models\Consenso;
use App\Models\RichiestaIscrizione;
use App\Services\Iscrizioni\AvvisiIscrizione;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Iscrizioni\IscrizioneApi;
use App\Services\Iscrizioni\IscrizioneException;
use App\Services\Moduli\DocumentiModulo;
use App\Services\Moduli\RegistroConsensi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST API v1 — domande di iscrizione (permessi iscrizioni:read / iscrizioni:write, #325). */
class IscrizioneApiController extends Controller
{
    use ApiV1Responses;
    use CorpoJson;

    private const STATI = [RichiestaIscrizione::STATO_IN_ATTESA, RichiestaIscrizione::STATO_APPROVATA, RichiestaIscrizione::STATO_RIFIUTATA];

    public function __construct(
        private readonly FormIscrizioneService $form,
        private readonly IscrizioneApi $iscrizioni,
    ) {}

    /** GET /api/v1/iscrizioni/schema — campi, consensi e documenti del modulo. */
    public function schema(Request $request): JsonResponse
    {
        $associazione = $this->associazione($request, $request->query('associazione_id'));

        return $associazione instanceof JsonResponse ? $associazione
            : response()->json(['success' => true, 'schema' => $this->iscrizioni->schema($associazione)]);
    }

    /** GET /api/v1/iscrizioni — lista paginata, dalla più recente; filtro stato. */
    public function index(Request $request): JsonResponse
    {
        $client = $this->apiClient($request);
        ['page' => $page, 'limit' => $limit] = $this->paginazione($request);
        $stato = $request->query('stato');
        if ($stato !== null && ! in_array($stato, self::STATI, true)) {
            return $this->apiError(400, 'invalid_stato', 'Valore di stato non valido. Ammessi: '.implode(', ', self::STATI).'.');
        }
        $associazioneId = $request->query('associazione_id');
        $filtro = $client->filtroAssociazione(is_string($associazioneId) ? $associazioneId : null);

        $query = RichiestaIscrizione::allTenants()
            ->when($filtro, fn (Builder $q) => $q->where('richieste_iscrizione.associazione_id', $filtro))
            ->when($stato, fn (Builder $q) => $q->where('stato', $stato));
        $totale = (clone $query)->count();
        $richieste = $query->with(['socio', 'account'])->latest()->orderBy('id')->forPage($page, $limit)->get();

        return response()->json([
            'success' => true, 'total' => $totale, 'page' => $page, 'limit' => $limit,
            'iscrizioni' => $richieste->map(fn (RichiestaIscrizione $r): array => $this->riga($r, $client->isGlobale()))->values(),
        ]);
    }

    /** GET /api/v1/iscrizioni/{id} — dettaglio con i dati inviati e i consensi. */
    public function show(Request $request, string $id): JsonResponse
    {
        $client = $this->apiClient($request);
        if (! $this->isUuidLike($id)) {
            return $this->apiError(400, 'invalid_id', 'ID della domanda non valido.');
        }
        $richiesta = RichiestaIscrizione::allTenants()
            ->when(! $client->isGlobale(), fn (Builder $q) => $q->where('richieste_iscrizione.associazione_id', $client->associazioneId))
            ->with(['socio', 'account'])->find($id);
        if ($richiesta === null) {
            return $this->apiError(404, 'not_found', 'Domanda di iscrizione non trovata.');
        }

        return response()->json(['success' => true, 'iscrizione' => $this->riga($richiesta, $client->isGlobale()) + [
            // Vuoti dopo la pulizia chiesta dalle regole di conservazione
            'dati_form' => (object) ($richiesta->dati_form ?? []),
            'referral_codice' => $richiesta->referral_codice,
            'motivo_rifiuto' => $richiesta->motivo_rifiuto,
            'delibera_numero' => $richiesta->delibera_numero,
            'delibera_data' => $richiesta->delibera_data?->toDateString(),
            'consensi' => $richiesta->socio_id === null ? [] : Consenso::query()->withoutGlobalScopes()
                ->where('associazione_id', $richiesta->associazione_id)->where('socio_id', $richiesta->socio_id)
                ->orderBy('created_at')->get()->map(fn (Consenso $c): array => [
                    'chiave' => $c->chiave, 'testo' => $c->testo, 'accettato' => (bool) $c->accettato, 'origine' => $c->origine, 'created_at' => $c->created_at?->toIso8601String(),
                ])->all(),
        ]]);
    }

    /**
     * POST /api/v1/iscrizioni — nuova domanda. Di base parte l'email con il
     * link di conferma e la domanda nasce solo al clic, come dal sito. Con
     * conferma_email false nasce subito, ma resta da deliberare.
     */
    public function store(Request $request, AvvisiIscrizione $avvisi, DocumentiModulo $documenti): JsonResponse
    {
        $corpo = $this->iscrizioni->comeDalModulo($this->pulisci($this->corpoJson($request)));
        $associazione = $this->associazione($request, $corpo['associazione_id'] ?? null);
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        if (! $associazione->iscrizioni()->iscrizioni_socio_aperte) {
            return $this->apiError(409, 'registration_closed', 'Le iscrizioni a questa associazione non sono aperte.');
        }
        if ($this->iscrizioni->soloDallaPagina($associazione)) {
            return $this->apiError(409, 'web_form_required', 'Il modulo chiede la firma o il certificato medico, che via API non si possono inviare: usa la pagina '.route('pubblico.iscriviti', ['associazione' => $associazione->slug]).'.');
        }
        if ($documenti->statutoNonApribile($associazione)) {
            return $this->apiError(409, 'site_disabled', 'Lo Statuto da accettare si legge sul sito dell\'associazione, che è spento.');
        }
        if (isset($corpo['versione']) && $corpo['versione'] !== $this->iscrizioni->versione($associazione)) {
            return $this->apiError(409, 'schema_changed', 'I consensi o i documenti del modulo sono cambiati: rileggi GET /iscrizioni/schema e mostrali di nuovo.');
        }

        $regole = $this->iscrizioni->regole($associazione, $corpo);
        $nonPrevisti = $this->iscrizioni->nonPrevisti($corpo, $regole);
        if ($nonPrevisti !== []) {
            return $this->errore('unexpected_field', 'Campi non previsti dal modulo di iscrizione: '.implode(', ', $nonPrevisti).'. Quelli ammessi sono in GET /iscrizioni/schema.');
        }
        $attributi = array_map(mb_strtolower(...), FormIscrizioneService::LABELS);
        foreach ($this->form->schema($associazione)['campi_personalizzati'] as $campo) {
            $attributi['custom_field.'.$campo->id] = $campo->nome_campo;
        }
        $dati = $this->valida($corpo, $regole, app(RegistroConsensi::class)->messaggi($associazione), $attributi);

        $conferma = filter_var($dati['conferma_email'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $ip = $dati['ip_richiedente'] ?? null;
        $referral = $dati['referral_codice'] ?? null;
        $dati = array_diff_key($dati, array_flip(IscrizioneApi::OPZIONI)) + ['origine' => FormIscrizioneService::ORIGINE_API];

        if ($conferma && ! $associazione->isVisibilePubblicamente()) {
            return $this->apiError(409, 'site_disabled', 'Il link di conferma si apre sul sito dell\'associazione, che è spento.');
        }
        if (! $conferma && $associazione->isIscrizioneDiretta()) {
            return $this->apiError(409, 'confirmation_required', 'Con l\'iscrizione diretta l\'email va sempre confermata: togli conferma_email.');
        }

        try {
            if ($conferma) {
                $pendente = $this->form->preparaConfermaOspite($dati, $associazione, $ip, $referral);
                if ($pendente !== null) {
                    $avvisi->conferma($pendente, $associazione, $this->form->linkConferma($pendente, $associazione));
                }

                // Uguale anche se l'email è già di un socio, come sul sito
                return response()->json(['success' => true, 'stato' => 'da_confermare', 'message' => 'Se l\'indirizzo può essere iscritto, riceve un\'email con il link di conferma. La domanda nasce al clic.'], 202);
            }
            $richiesta = $this->form->salvaVerificata($dati, $associazione, $ip, $referral);
        } catch (IscrizioneException $e) {
            return $this->apiError(409, $e->getCode() === IscrizioneException::GIA_PRESENTE ? 'already_present' : 'registration_closed', $e->getCode() === IscrizioneException::GIA_PRESENTE
                ? 'C\'è già un socio o una domanda in attesa con questa email.' : $e->getMessage());
        }
        $avvisi->ricevuta($richiesta);

        return response()->json(['success' => true, 'iscrizione' => $this->riga($richiesta->load('socio'), $this->apiClient($request)->isGlobale())], 201);
    }

    /** L'associazione della credenziale; con una globale va indicata. */
    private function associazione(Request $request, mixed $id): Associazione|JsonResponse
    {
        $client = $this->apiClient($request);
        if (! $client->isGlobale()) {
            $id = $client->associazioneId;
        } elseif (! is_string($id) || ! $this->isUuidLike($id)) {
            return $this->apiError(400, 'missing_association', 'Con una credenziale globale serve associazione_id.');
        }

        return Associazione::query()->where('attiva', true)->find($id) ?? $this->apiError(404, 'not_found', 'Associazione non trovata.');
    }

    /** @return array<string, mixed> */
    private function riga(RichiestaIscrizione $richiesta, bool $globale): array
    {
        $dati = $richiesta->dati_form ?? [];
        $persona = $richiesta->socio ?? $richiesta->account;

        return [
            'id' => $richiesta->id,
            'stato' => $richiesta->stato,
            'nome' => $persona->nome ?? $dati['nome'] ?? null,
            'cognome' => $persona->cognome ?? $dati['cognome'] ?? null,
            'email' => $persona->email ?? $dati['email'] ?? null,
            'socio_id' => $richiesta->socio_id,
            'data_domanda' => $richiesta->dataDomanda()?->toDateString(),
            'presentata_il' => $richiesta->presentata_il?->toDateString(),
            'gestita_at' => $richiesta->gestita_at?->toIso8601String(),
        ] + ($globale ? ['associazione_id' => $richiesta->associazione_id] : []);
    }
}
