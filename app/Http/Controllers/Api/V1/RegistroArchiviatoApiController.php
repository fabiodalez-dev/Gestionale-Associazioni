<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Models\RegistroArchiviato;
use App\Services\Registro\RegistriArchiviati;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * REST API v1 — copie archiviate dei registri (#413). Due gruppi di rotte con
 * un permesso ciascuno, perché il libro soci contiene i codici fiscali di
 * tutti: /registri/protocollo e /registri/soci (libro soci e volontari).
 */
class RegistroArchiviatoApiController extends Controller
{
    use ElencoApi;
    use FileApi;

    /**
     * GET /api/v1/registri/protocollo e /api/v1/registri/soci — ogni riga è un PDF; un registro lungo ne ha più d'uno, con lo stesso lotto.
     *
     * @response array{success: bool, total: int, page: int, limit: int, registri: list<array{id: string, associazione_id: string, tipo: string, anno: int|null, lotto: string, parte: int, parti: int, righe: int, codice_verifica: string|null, sha256: string|null, annullato_il: string|null, created_at: string|null}>}
     */
    #[QueryParameter('anno', 'Solo per il protocollo: libro soci e volontari si archiviano interi, senza anno', type: 'int')]
    #[QueryParameter('tipo', 'protocollo, libro_soci o volontari', type: 'string')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $filtri = Validator::make($request->query(), [
            'anno' => ['nullable', 'integer', 'between:2000,2100'],
            'tipo' => ['nullable', 'string', Rule::in($this->tipi($request))],
        ]);
        if ($filtri->fails()) {
            return $this->apiError(400, 'invalid_filter', $filtri->errors()->first());
        }

        return $this->elenco($request, 'registri', $this->query($request)->where(array_filter($filtri->validated())), $this->riga(...));
    }

    /**
     * GET /api/v1/registri/protocollo/{id} e /api/v1/registri/soci/{id}
     *
     * @response array{success: bool, registro: array{id: string, associazione_id: string, tipo: string, anno: int|null, lotto: string, parte: int, parti: int, righe: int, codice_verifica: string|null, sha256: string|null, annullato_il: string|null, created_at: string|null}}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $registro = $this->query($request)->find($id);

        return $registro === null ? $this->nonTrovato() : response()->json(['success' => true, 'registro' => $this->riga($registro)]);
    }

    /** GET /api/v1/registri/protocollo/{id}/pdf e /api/v1/registri/soci/{id}/pdf — il file archiviato, mai rigenerato. */
    public function pdf(Request $request, string $id, RegistriArchiviati $archivio): JsonResponse|BinaryFileResponse
    {
        $registro = $this->query($request)->find($id);
        if ($registro === null) {
            return $this->nonTrovato();
        }
        $percorso = $archivio->percorso($registro);
        if ($percorso === null) {
            return $this->apiError(409, 'file_not_intact', 'Il file manca o non è più quello archiviato: va recuperato da un backup.');
        }
        $this->registraScarico($request, $registro, $registro->titolo.' scaricato');

        return response()->download($percorso, $registro->nomeFile(), $this->intestazioniFile('application/pdf') + ['X-Document-Sha256' => (string) $registro->verifica?->impronta]);
    }

    private function nonTrovato(): JsonResponse
    {
        return $this->apiError(404, 'not_found', 'Registro non trovato.');
    }

    /** @return list<string> quelli che il permesso della rotta lascia vedere */
    private function tipi(Request $request): array
    {
        return $request->routeIs('api.v1.registri.soci.*') ? [RegistroArchiviato::LIBRO_SOCI, RegistroArchiviato::VOLONTARI] : [RegistroArchiviato::PROTOCOLLO];
    }

    /** @return Builder<RegistroArchiviato> */
    private function query(Request $request): Builder
    {
        return $this->visibili(RegistroArchiviato::allTenants(), $this->apiClient($request))->whereIn('tipo', $this->tipi($request))
            ->with(['verifica' => fn ($q) => $q->withoutGlobalScopes()]);
    }

    /** @return array<string, mixed> */
    private function riga(RegistroArchiviato $registro): array
    {
        return [
            'id' => $registro->id,
            'associazione_id' => $registro->associazione_id,
            'tipo' => $registro->tipo,
            'anno' => $registro->anno,
            'lotto' => $registro->lotto,
            'parte' => $registro->parte,
            'parti' => $registro->parti,
            'righe' => $registro->righe,
            'codice_verifica' => $registro->verifica?->codice_formattato,
            'sha256' => $registro->verifica?->impronta,
            // Una copia nuova del protocollo annulla quella di prima, che resta in elenco
            'annullato_il' => $registro->verifica?->annullato_at?->toIso8601String(),
            'created_at' => $registro->created_at?->toIso8601String(),
        ];
    }
}
