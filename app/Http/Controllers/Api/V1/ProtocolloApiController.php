<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Models\Associazione;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\Utente;
use App\Models\Verbale;
use App\Support\Media\CaricaAllegato;
use Closure;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST API v1 — protocollo della corrispondenza (permessi protocollo:read,
 * protocollo:write e protocollo.allegati:read, #331 e #375). Un numero assegnato non si elimina: per questo
 * ogni invio porta l'identificativo del messaggio, e lo stesso messaggio non
 * prende mai due numeri.
 */
class ProtocolloApiController extends Controller
{
    use CorpoJson;
    use ElencoApi;
    use FileApi;

    /**
     * GET /api/v1/protocollo — filtri anno, verso, mezzo, cerca e identificativo_messaggio.
     *
     * @response array{success: bool, total: int, page: int, limit: int, protocollo: list<array{id: string, associazione_id: string, numero_completo: string, anno: int, numero: int, verso: string, mezzo: string, data: string, corrispondente: string, oggetto: string, riferimento: string|null, identificativo_messaggio: string|null, scadenza_il: string|null, evasa_il: string|null, precedente_id: string|null, progetto_id: string|null, annullata_il: string|null, motivo_annullo: string|null, created_at: string|null}>}
     */
    #[QueryParameter('anno', 'Anno di protocollo', type: 'int')]
    #[QueryParameter('verso', 'entrata o uscita', type: 'string')]
    #[QueryParameter('mezzo', 'pec, email, posta, raccomandata, mano o portale', type: 'string')]
    #[QueryParameter('cerca', 'Testo in oggetto, corrispondente o riferimento', type: 'string')]
    #[QueryParameter('identificativo_messaggio', 'Il messaggio con questo identificativo', type: 'string')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $filtri = Validator::make($request->query(), [
            'anno' => ['nullable', 'integer', 'between:2000,2100'],
            'verso' => ['nullable', 'string', Rule::in(array_keys(RegistrazioneProtocollo::VERSI))],
            'mezzo' => ['nullable', 'string', Rule::in(array_keys(RegistrazioneProtocollo::MEZZI))],
            'cerca' => ['nullable', 'string', 'max:200'],
            'identificativo_messaggio' => ['nullable', 'string', 'max:255'],
        ]);
        if ($filtri->fails()) {
            return $this->apiError(400, 'invalid_filter', $filtri->errors()->first());
        }
        $scelti = array_filter($filtri->validated(), fn (mixed $v): bool => $v !== null);
        $cerca = $scelti['cerca'] ?? null;
        if (isset($scelti['identificativo_messaggio'])) {
            $scelti['identificativo_messaggio'] = RegistrazioneProtocollo::identificativo($scelti['identificativo_messaggio']);
        }

        return $this->elenco($request, 'protocollo', $this->query($request)
            ->where(array_diff_key($scelti, ['cerca' => 1]))
            ->when($cerca, fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereLike('oggetto', "%{$cerca}%")->orWhereLike('corrispondente', "%{$cerca}%")->orWhereLike('riferimento', "%{$cerca}%"))),
            $this->riga(...));
    }

    /**
     * GET /api/v1/protocollo/{id} — con gli allegati, senza il loro contenuto.
     *
     * @response array{success: bool, registrazione: array{id: string, associazione_id: string, numero_completo: string, anno: int, numero: int, verso: string, mezzo: string, data: string, corrispondente: string, oggetto: string, riferimento: string|null, identificativo_messaggio: string|null, scadenza_il: string|null, evasa_il: string|null, precedente_id: string|null, progetto_id: string|null, annullata_il: string|null, motivo_annullo: string|null, created_at: string|null, allegati: list<array{id: int|string, nome: string, dimensione: int, sha256: string|null}>}}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $registrazione = $this->query($request)->find($id);

        return $registrazione === null ? $this->nonTrovata() : response()->json(['success' => true, 'registrazione' => $this->conAllegati($registrazione)]);
    }

    /** POST /api/v1/protocollo — assegna il numero; 409 se il messaggio ce l'ha già. */
    public function store(Request $request): JsonResponse
    {
        $corpo = $this->pulisci($this->corpoJson($request));
        $associazione = $this->associazioneScelta($request, $corpo['associazione_id'] ?? null);
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        $utente = $this->proprietario($request);
        $dati = $this->valida($corpo, [
            'verso' => ['required', 'string', Rule::in(array_keys(RegistrazioneProtocollo::VERSI))],
            'mezzo' => ['required', 'string', Rule::in(array_keys(RegistrazioneProtocollo::MEZZI))],
            'data' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:today'],
            'corrispondente' => ['required', 'string', 'max:200'],
            'oggetto' => ['required', 'string', 'max:255'],
            'riferimento' => ['nullable', 'string', 'max:100'],
            // Senza, chi ritenta dopo un errore di rete consumerebbe un altro numero
            'identificativo_messaggio' => ['required', 'string', 'max:255', function (string $campo, mixed $valore, Closure $fail): void {
                if (RegistrazioneProtocollo::identificativo(is_string($valore) ? $valore : null) === null) {
                    $fail('non è un identificativo.');
                }
            }],
            'scadenza_il' => ['nullable', 'string', 'date_format:Y-m-d'],
            'precedente_id' => ['nullable', 'uuid', Rule::exists('protocollo', 'id')->where('associazione_id', $associazione->id)],
            'progetto_id' => $utente === null || $utente->can('viewAny', Progetto::class)
                ? ['nullable', 'uuid', Rule::exists('progetti', 'id')->where('associazione_id', $associazione->id)] : ['prohibited'],
        ]);
        $dati['identificativo_messaggio'] = RegistrazioneProtocollo::identificativo($dati['identificativo_messaggio']);

        [$registrazione, $nuova] = DB::transaction(function () use ($associazione, $dati, $utente): array {
            // Due invii insieme: il secondo aspetta qui e trova il primo
            Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
            // Anche se annullata: rileggere la casella non deve darle un altro numero
            $gia = RegistrazioneProtocollo::conIdentificativo($dati['identificativo_messaggio'], $associazione->id, true);

            return $gia !== null ? [$gia, false]
                : [RegistrazioneProtocollo::registra($associazione->id, $dati + ['registrata_da' => $utente?->id]), true];
        });
        if (! $nuova) {
            // Con gli allegati: chi si è fermato a metà sa quali mancano
            return response()->json([
                'success' => false,
                'error' => 'Questo messaggio è già registrato con il numero '.$registrazione->numero_completo.'.',
                'code' => 'duplicate_protocollo',
                'registrazione' => array_intersect_key($this->conAllegati($registrazione), ['id' => 1, 'numero_completo' => 1, 'annullata_il' => 1, 'allegati' => 1]),
            ], 409);
        }

        return response()->json(['success' => true, 'registrazione' => $this->conAllegati($registrazione->refresh())], 201);
    }

    /** POST /api/v1/protocollo/{id}/allegati — un file per volta (multipart, campo «file»); lo stesso file non si aggiunge due volte. */
    public function allega(Request $request, string $id): JsonResponse
    {
        $registrazione = $this->query($request)->find($id);
        if ($registrazione === null) {
            return $this->nonTrovata();
        }
        $utente = $this->proprietario($request);
        if ($utente !== null && ! $utente->can('update', $registrazione)) {
            return $this->apiError(403, 'permission_denied', 'Il proprietario del token non può aggiungere allegati al protocollo.');
        }
        $file = $this->valida(['file' => $request->file('file')], ['file' => ['required', 'file', 'mimes:'.AllegatiController::ESTENSIONI, 'max:20480']])['file'];
        $impronta = $file instanceof UploadedFile ? hash_file('sha256', $file->getRealPath()) : false;
        if ($impronta === false) {
            return $this->errore('invalid_field', 'Il file non si riesce a leggere.');
        }

        return DB::transaction(function () use ($registrazione, $file, $impronta, $utente): JsonResponse {
            $registrazione = RegistrazioneProtocollo::allTenants()->lockForUpdate()->findOrFail($registrazione->id);
            if ($registrazione->annullata_il !== null) {
                return $this->apiError(409, 'protocollo_annullato', 'La registrazione è annullata: non si aggiungono allegati.');
            }
            $trova = fn (): ?Media => $registrazione->media()->where('collection_name', Verbale::COLLEZIONE_ALLEGATI)->get()
                ->first(fn (Media $m): bool => $m->getCustomProperty(CaricaAllegato::IMPRONTA) === $impronta);
            $gia = $trova();
            if ($gia === null) {
                CaricaAllegato::su($registrazione, $file, $utente?->id);
            }
            $allegato = $gia ?? $trova();

            return response()->json(['success' => true, 'allegato' => $allegato === null ? null : $this->rigaAllegato($allegato)], $gia === null ? 201 : 200);
        });
    }

    /** GET /api/v1/protocollo/{id}/allegati/{allegato} — il documento, con il suo permesso (protocollo.allegati:read). */
    public function allegato(Request $request, string $id, int $allegato): JsonResponse|StreamedResponse
    {
        $registrazione = $this->query($request)->find($id);
        $media = $registrazione?->getMedia(Verbale::COLLEZIONE_ALLEGATI)->firstWhere('id', $allegato);
        // Controllato prima: a risposta iniziata si potrebbe solo mandare un file vuoto
        if ($registrazione === null || $media === null || ! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
            return $this->apiError(404, 'not_found', 'Allegato non trovato.');
        }
        $this->registraScarico($request, $registrazione, 'Documento del protocollo scaricato');

        return response()->streamDownload(function () use ($media): void {
            $stream = $media->stream();
            fpassthru($stream);
            fclose($stream);
        }, AllegatiController::nomeAllegato($media), $this->intestazioniFile($media->mime_type ?: 'application/octet-stream'));
    }

    /**
     * PUT /api/v1/protocollo/{id} — termine, risposta e progetto; il resto di una
     * registrazione numerata non cambia. Ciò che manca resta com'era, null svuota.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $registrazione = $this->query($request)->find($id);
        if ($registrazione === null) {
            return $this->nonTrovata();
        }
        $utente = $this->proprietario($request);
        if ($utente !== null && ! $utente->can('update', $registrazione)) {
            return $this->apiError(403, 'permission_denied', 'Il proprietario del token non può modificare il protocollo.');
        }
        $dati = $this->valida($this->pulisci($this->corpoJson($request)), [
            'scadenza_il' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
            'evasa' => ['sometimes', 'required', 'boolean'],
            'precedente_id' => ['bail', 'sometimes', 'nullable', 'uuid', function (string $campo, mixed $valore, Closure $fail) use ($registrazione): void {
                $precedente = RegistrazioneProtocollo::allTenants()->where('associazione_id', $registrazione->associazione_id)->find($valore);
                if ($precedente === null) {
                    $fail('non è una registrazione di questa associazione.');
                } elseif ([$precedente->anno, $precedente->numero] >= [$registrazione->anno, $registrazione->numero]) {
                    // Così non si creano catene che tornano al punto di partenza
                    $fail('si può rispondere solo a una registrazione precedente.');
                }
            }],
            'progetto_id' => $utente === null || $utente->can('viewAny', Progetto::class)
                ? ['sometimes', 'nullable', 'uuid', Rule::exists('progetti', 'id')->where('associazione_id', $registrazione->associazione_id)] : ['missing'],
        ]);
        if ($dati === []) {
            return $this->apiError(400, 'no_valid_fields', 'Nessun campo aggiornabile presente nel body.');
        }

        return DB::transaction(function () use ($registrazione, $dati): JsonResponse {
            $registrazione = RegistrazioneProtocollo::allTenants()->lockForUpdate()->findOrFail($registrazione->id);
            if ($registrazione->annullata_il !== null) {
                return $this->apiError(409, 'protocollo_annullato', 'La registrazione è annullata: non si modifica.');
            }
            $registrazione->update(array_diff_key($dati, ['evasa' => 1])
                // Ripetere «evasa» non cambia quando è stata evasa
                + (isset($dati['evasa']) ? ['evasa_il' => $dati['evasa'] ? ($registrazione->evasa_il ?? now()) : null] : []));

            // Solo ciò che si può cambiare: chi scrive e non legge non ricava oggetto e corrispondente
            return response()->json(['success' => true, 'registrazione' => array_intersect_key($this->riga($registrazione), ['id' => 1, 'numero_completo' => 1, 'scadenza_il' => 1, 'evasa_il' => 1, 'precedente_id' => 1, 'progetto_id' => 1])]);
        });
    }

    /** Null con una chiave API, che non è di nessuno in particolare. */
    private function proprietario(Request $request): ?Utente
    {
        $utente = $request->attributes->get('api_utente');

        return $utente instanceof Utente ? $utente : null;
    }

    private function nonTrovata(): JsonResponse
    {
        return $this->apiError(404, 'not_found', 'Registrazione non trovata.');
    }

    /** @return Builder<RegistrazioneProtocollo> */
    private function query(Request $request): Builder
    {
        return $this->visibili(RegistrazioneProtocollo::allTenants(), $this->apiClient($request));
    }

    /** @return array<string, mixed> */
    private function riga(RegistrazioneProtocollo $r): array
    {
        return [
            'id' => $r->id,
            'associazione_id' => $r->associazione_id,
            'numero_completo' => $r->numero_completo,
            'anno' => $r->anno,
            'numero' => $r->numero,
            'verso' => $r->verso,
            'mezzo' => $r->mezzo,
            'data' => $r->data->toDateString(),
            'corrispondente' => $r->corrispondente,
            'oggetto' => $r->oggetto,
            'riferimento' => $r->riferimento,
            'identificativo_messaggio' => $r->identificativo_messaggio,
            'scadenza_il' => $r->scadenza_il?->toDateString(),
            'evasa_il' => $r->evasa_il?->toIso8601String(),
            'precedente_id' => $r->precedente_id,
            'progetto_id' => $r->progetto_id,
            'annullata_il' => $r->annullata_il?->toIso8601String(),
            'motivo_annullo' => $r->motivo_annullo,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function conAllegati(RegistrazioneProtocollo $registrazione): array
    {
        return $this->riga($registrazione) + ['allegati' => $registrazione->getMedia(Verbale::COLLEZIONE_ALLEGATI)->map($this->rigaAllegato(...))->values()->all()];
    }

    /** @return array{id: int|string, nome: string, dimensione: int, sha256: string|null} */
    private function rigaAllegato(Media $allegato): array
    {
        $impronta = $allegato->getCustomProperty(CaricaAllegato::IMPRONTA);

        return ['id' => $allegato->id, 'nome' => AllegatiController::nomeAllegato($allegato), 'dimensione' => (int) $allegato->size, 'sha256' => is_string($impronta) ? $impronta : null];
    }
}
