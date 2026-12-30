<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Models\MessaggioSegreteria;
use App\Models\RichiestaSegreteria;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST API v1 — richieste dei soci alla segreteria (permesso segreteria:read,
 * #373). Con un token di chi segue solo alcune sedi escono quelle dei suoi soci.
 */
class SegreteriaApiController extends Controller
{
    use ElencoApi;
    use FileApi;

    /**
     * GET /api/v1/segreteria — dalla più recente, senza i messaggi.
     *
     * @response array{success: bool, total: int, page: int, limit: int, richieste: list<array{id: string, associazione_id: string, socio_id: string, richiedente: string, da_tutore: bool, argomento: string, oggetto: string, stato: string, da_rispondere: bool, assegnata_a: string|null, ultimo_messaggio_il: string|null, chiusa_il: string|null, created_at: string|null}>}
     */
    #[QueryParameter('stato', 'nuova, in_corso o chiusa', type: 'string')]
    #[QueryParameter('da_rispondere', '1 per quelle che aspettano una risposta, 0 per le altre', type: 'bool')]
    #[QueryParameter('argomento', 'quota, tessera, attivita, documenti, dati o altro', type: 'string')]
    #[QueryParameter('assegnata_a', 'Identificativo dell\'incaricato', type: 'string')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $filtri = Validator::make($request->query(), [
            'stato' => ['nullable', 'string', Rule::in(array_keys(RichiestaSegreteria::STATI))],
            'da_rispondere' => ['nullable', 'in:0,1,true,false'],
            'argomento' => ['nullable', 'string', Rule::in(array_keys(RichiestaSegreteria::ARGOMENTI))],
            'assegnata_a' => ['nullable', 'uuid'],
        ]);
        if ($filtri->fails()) {
            return $this->apiError(400, 'invalid_filter', $filtri->errors()->first());
        }
        $scelti = array_filter($filtri->validated(), fn (mixed $v): bool => $v !== null);
        if (isset($scelti['da_rispondere'])) {
            $scelti['da_rispondere'] = $request->boolean('da_rispondere');
        }

        return $this->elenco($request, 'richieste', $this->query($request)->where($scelti), $this->riga(...));
    }

    /**
     * GET /api/v1/segreteria/{id} — con i messaggi, dal primo.
     *
     * @response array{success: bool, richiesta: array{id: string, associazione_id: string, socio_id: string, richiedente: string, da_tutore: bool, argomento: string, oggetto: string, stato: string, da_rispondere: bool, assegnata_a: string|null, ultimo_messaggio_il: string|null, chiusa_il: string|null, created_at: string|null, messaggi: list<array{id: string, dalla_segreteria: bool, autore: string, testo: string, allegato: array{nome: string, dimensione: int}|null, created_at: string|null}>}}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $richiesta = $this->query($request)->find($id);

        return $richiesta === null ? $this->apiError(404, 'not_found', 'Richiesta non trovata.')
            : response()->json(['success' => true, 'richiesta' => $this->riga($richiesta) + [
                'messaggi' => $richiesta->messaggi()->withoutGlobalScope('associazione')->with('media')->get()->map($this->messaggio(...))->values()->all(),
            ]]);
    }

    /** GET /api/v1/segreteria/{id}/messaggi/{messaggio}/allegato — il file, sempre come download. */
    public function allegato(Request $request, string $id, string $messaggio): JsonResponse|StreamedResponse
    {
        $richiesta = $this->query($request)->find($id);
        $media = $richiesta?->messaggi()->withoutGlobalScope('associazione')->find($messaggio)?->allegato();
        // Controllato prima: a risposta iniziata si potrebbe solo mandare un file vuoto
        if ($richiesta === null || $media === null || ! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
            return $this->apiError(404, 'not_found', 'Allegato non trovato.');
        }
        $this->registraScarico($request, $richiesta, 'Allegato di una richiesta alla segreteria scaricato');

        return response()->streamDownload(function () use ($media): void {
            $stream = $media->stream();
            fpassthru($stream);
            fclose($stream);
        }, AllegatiController::nomeAllegato($media), $this->intestazioniFile($media->mime_type ?: 'application/octet-stream'));
    }

    /** @return Builder<RichiestaSegreteria> */
    private function query(Request $request): Builder
    {
        return $this->visibili(RichiestaSegreteria::allTenants(), $this->apiClient($request));
    }

    /** @return array<string, mixed> */
    private function riga(RichiestaSegreteria $r): array
    {
        return [
            'id' => $r->id,
            'associazione_id' => $r->associazione_id,
            'socio_id' => $r->socio_id,
            'richiedente' => $r->richiedente,
            'da_tutore' => $r->da_tutore,
            'argomento' => $r->argomento,
            'oggetto' => $r->oggetto,
            'stato' => $r->stato,
            'da_rispondere' => $r->da_rispondere,
            'assegnata_a' => $r->assegnata_a,
            'ultimo_messaggio_il' => $r->ultimo_messaggio_il->toIso8601String(),
            'chiusa_il' => $r->chiusa_il?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function messaggio(MessaggioSegreteria $m): array
    {
        $allegato = $m->allegato();

        return [
            'id' => $m->id,
            'dalla_segreteria' => $m->dalla_segreteria,
            'autore' => $m->autore,
            'testo' => $m->testo,
            'allegato' => $allegato === null ? null : ['nome' => AllegatiController::nomeAllegato($allegato), 'dimensione' => (int) $allegato->size],
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }
}
