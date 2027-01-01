<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Economia\DonazioneAdminController;
use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\Movimento;
use App\Models\Ricevuta;
use App\Models\Utente;
use App\Services\Economia\DonazioneService;
use App\Services\Pagamenti\RicevutaService;
use App\Support\OraItaliana;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

/** REST API v1 — donazioni (permessi donazioni:read, #325, donazioni.ricevute:read, #379, e donazioni:write, #419). */
class DonazioneApiController extends Controller
{
    use CorpoJson;
    use ElencoApi;
    use FileApi;

    /**
     * GET /api/v1/donazioni — lista paginata; filtro stato.
     *
     * @response array{success: bool, total: int, page: int, limit: int, donazioni: list<array{id: string, associazione_id: string, importo: string, stato: string, anonimo: bool, donatore_nome: string|null, donatore_email: string|null, donatore_codice_fiscale: string|null, gateway: string|null, ricorrente: bool, pagata_at: string|null, rimborsata_il: string|null, created_at: string|null}>}
     */
    #[QueryParameter('stato', 'in_attesa, pagata o annullata', type: 'string')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $stato = $this->stato($request, Donazione::STATI);
        if ($stato instanceof JsonResponse) {
            return $stato;
        }

        return $this->elenco($request, 'donazioni', Donazione::allTenants()->when($stato, fn (Builder $q) => $q->where('stato', $stato)),
            fn (Donazione $d): array => $this->riga($d, $this->recapiti($request)));
    }

    /**
     * GET /api/v1/donazioni/{id}
     *
     * @response array{success: bool, donazione: array{id: string, associazione_id: string, importo: string, stato: string, anonimo: bool, donatore_nome: string|null, donatore_email: string|null, donatore_codice_fiscale: string|null, gateway: string|null, ricorrente: bool, pagata_at: string|null, rimborsata_il: string|null, created_at: string|null}}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $donazione = $this->visibili(Donazione::allTenants(), $this->apiClient($request))->whereKey($id)->first();

        return $donazione === null ? $this->apiError(404, 'not_found', 'Donazione non trovata.')
            : response()->json(['success' => true, 'donazione' => $this->riga($donazione, $this->recapiti($request))]);
    }

    /** @return list<string> quelli della segreteria, più i conti collegati al gestionale */
    public static function metodi(): array
    {
        return [...array_keys(DonazioneAdminController::METODI), 'stripe', 'paypal'];
    }

    /**
     * POST /api/v1/donazioni — una donazione già ricevuta altrove. Con lo
     * stesso gateway e transaction_id si registra una volta sola. O nasce
     * anche il movimento di prima nota, o non nasce niente.
     */
    public function store(Request $request, DonazioneService $donazioni): JsonResponse
    {
        $corpo = $this->pulisci($this->corpoJson($request));
        $associazione = $this->associazioneScelta($request, $corpo['associazione_id'] ?? null);
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        if (is_string($corpo['donatore_codice_fiscale'] ?? null)) {
            $corpo['donatore_codice_fiscale'] = strtoupper((string) preg_replace('/\s+/', '', $corpo['donatore_codice_fiscale']));
        }
        $anonimo = filter_var($corpo['anonimo'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $dati = $this->valida($corpo, [
            // Senza nome non c'è a chi intestare la ricevuta: solo chi è anonimo può mancare
            'donatore_nome' => [Rule::requiredIf(! $anonimo || isset($corpo['donatore_codice_fiscale'])), 'nullable', 'string', 'max:150'],
            'donatore_email' => ['nullable', 'string', 'email:rfc', 'max:255'],
            'donatore_codice_fiscale' => ['bail', 'nullable', 'string', 'max:16', 'codice_fiscale'],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999'],
            'pagata_at' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::adesso()->toDateString()],
            'gateway' => ['required', 'string', Rule::in(self::metodi())],
            'transaction_id' => ['nullable', 'string', 'max:191'],
            'anonimo' => ['sometimes', 'required', 'boolean'],
            'no_precompilata' => ['sometimes', 'required', 'boolean'],
            'invia_email_ricevuta' => ['sometimes', 'required', 'boolean'],
        ] + DonazioneAdminController::regolaRaccolta($associazione->id));
        $email = (bool) ($dati['invia_email_ricevuta'] ?? false);
        unset($dati['invia_email_ricevuta']);

        [$donazione, $nuova] = DB::transaction(function () use ($associazione, $dati, $donazioni): array {
            // Due invii insieme: il secondo aspetta qui e trova la prima
            Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
            $gia = ! isset($dati['transaction_id']) ? null : Donazione::allTenants()->where('associazione_id', $associazione->id)
                ->where('gateway', $dati['gateway'])->where('transaction_id', $dati['transaction_id'])->first();
            if ($gia !== null) {
                return [$gia, false];
            }
            $donazione = $donazioni->registraPagata(['associazione_id' => $associazione->id] + $dati, ricevuta: false);
            // La prima nota delle donazioni non si ferma sugli errori: qui senza movimento si annulla tutto
            throw_if($this->movimento($donazione) === null, RuntimeException::class, 'Donazione dall\'API senza movimento di prima nota.');

            return [$donazione, true];
        }, 3);
        if (! $nuova && abs((float) $donazione->importo - (float) $dati['importo']) >= 0.005) {
            return response()->json(['success' => false, 'error' => 'Questa transazione è già registrata con un altro importo: va controllata a mano.', 'code' => 'amount_mismatch', 'donazione' => $this->esito($donazione)], 409);
        }
        if ($nuova && $email) {
            $donazioni->inviaRicevutaBestEffort($donazione);
        }

        return response()->json(['success' => true, 'already_exists' => ! $nuova, 'donazione' => $this->esito($donazione)], $nuova ? 201 : 200);
    }

    private function movimento(Donazione $donazione): ?string
    {
        return Movimento::allTenants()->withoutGlobalScope('sede')->where('origine_type', $donazione->getMorphClass())->where('origine_id', $donazione->id)->value('id');
    }

    /**
     * Senza i dati di chi ha donato: chi scrive e non legge non li ricava da qui.
     *
     * @return array<string, mixed>
     */
    private function esito(Donazione $donazione): array
    {
        $ricevuta = Ricevuta::allTenants()->where('donazione_id', $donazione->id)->first();

        return [
            'id' => $donazione->id,
            'importo' => number_format((float) $donazione->importo, 2, '.', ''),
            'stato' => $donazione->stato,
            'pagata_at' => OraItaliana::di($donazione->pagata_at)?->toDateString(),
            'gateway' => $donazione->gateway,
            'transaction_id' => $donazione->transaction_id,
            'rimborsata_il' => $donazione->rimborsata_il?->toDateString(),
            'movimento_id' => $this->movimento($donazione),
            'ricevuta' => $ricevuta === null ? null : ['id' => $ricevuta->id, 'numero' => $ricevuta->numero_completo],
        ];
    }

    /**
     * GET /api/v1/donazioni/{id}/ricevuta.pdf — solo una ricevuta già emessa:
     * emetterla da qui consumerebbe un numero. Di una donazione anonima l'API
     * non dice chi l'ha fatta, e la ricevuta lo direbbe.
     */
    public function ricevuta(Request $request, RicevutaService $ricevute, string $id): JsonResponse|Response
    {
        $donazione = $this->visibili(Donazione::allTenants(), $this->apiClient($request))->whereKey($id)->first();
        if ($donazione === null) {
            return $this->apiError(404, 'not_found', 'Donazione non trovata.');
        }
        if (! $this->recapiti($request)) {
            return $this->apiError(403, 'permission_denied', 'Il proprietario del token non vede i dati dei donatori.');
        }
        if ($donazione->anonimo) {
            return $this->apiError(409, 'anonymous_donation', 'La donazione è anonima: la ricevuta si scarica solo dal gestionale.');
        }
        $ricevuta = Ricevuta::allTenants()->where('donazione_id', $donazione->id)->first();
        if ($ricevuta === null) {
            return $this->apiError(409, 'receipt_not_issued', 'La ricevuta non è stata emessa. Dopo una donazione appena arrivata riprova tra qualche secondo.');
        }
        $this->registraScarico($request, $donazione, 'Ricevuta della donazione scaricata');

        return response($ricevute->pdfContent($ricevuta), 200, $this->intestazioniFile('application/pdf')
            + ['Content-Disposition' => 'attachment; filename="'.$ricevute->nomeFile($ricevuta).'"']);
    }

    /** Email e codice fiscale dei donatori, come nelle pagine: con un token dipende da chi lo possiede. */
    private function recapiti(Request $request): bool
    {
        $utente = $request->attributes->get('api_utente');

        return ! $utente instanceof Utente || $utente->vedeRecapiti();
    }

    /**
     * Di una donazione anonima non esce chi l'ha fatta.
     *
     * @return array<string, mixed>
     */
    private function riga(Donazione $donazione, bool $recapiti): array
    {
        $anonimo = (bool) $donazione->anonimo;

        return [
            'id' => $donazione->id,
            'associazione_id' => $donazione->associazione_id,
            'importo' => $donazione->importo,
            'stato' => $donazione->stato,
            'anonimo' => $anonimo,
            'donatore_nome' => $anonimo ? null : $donazione->donatore_nome,
            'donatore_email' => $anonimo || ! $recapiti ? null : $donazione->donatore_email,
            'donatore_codice_fiscale' => $anonimo || ! $recapiti ? null : $donazione->donatore_codice_fiscale,
            'gateway' => $donazione->gateway,
            'ricorrente' => $donazione->ricorrenza_id !== null,
            'pagata_at' => $donazione->pagata_at?->toIso8601String(),
            'rimborsata_il' => $donazione->rimborsata_il?->toDateString(),
            'created_at' => $donazione->created_at?->toIso8601String(),
        ];
    }
}
