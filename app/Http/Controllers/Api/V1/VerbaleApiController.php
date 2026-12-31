<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Models\Verbale;
use App\Services\Verbali\FirmaVerbale;
use App\Services\Verbali\PdfVerbale;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST API v1 — verbali degli organi sociali, per archiviarli altrove
 * (permessi verbali:read e verbali.pdf:read, #413). PDF e allegati escono solo
 * da un verbale approvato o firmato da tutti: una bozza non è un documento.
 */
class VerbaleApiController extends Controller
{
    use ElencoApi;
    use FileApi;

    /**
     * GET /api/v1/verbali — filtri anno, tipo_riunione e approvato.
     *
     * @response array{success: bool, total: int, page: int, limit: int, verbali: list<array{id: string, associazione_id: string, numero_completo: string|null, anno: int|null, numero: int|null, titolo: string, tipo_riunione: string, data_riunione: string, approvato: bool, data_approvazione: string|null, firme_previste: int, firme_raccolte: int, pdf_disponibile: bool, created_at: string|null, updated_at: string|null}>}
     */
    #[QueryParameter('anno', 'Anno del verbale', type: 'int')]
    #[QueryParameter('tipo_riunione', 'Assemblea Ordinaria, Assemblea Straordinaria, Consiglio Direttivo o Commissione', type: 'string')]
    #[QueryParameter('approvato', '1: solo gli approvati; 0: solo gli altri', type: 'int')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $filtri = Validator::make($request->query(), [
            'anno' => ['nullable', 'integer', 'between:1900,2100'],
            'tipo_riunione' => ['nullable', 'string', Rule::in(Verbale::TIPI_RIUNIONE)],
            'approvato' => ['nullable', 'string', Rule::in(['0', '1'])],
        ]);
        if ($filtri->fails()) {
            return $this->apiError(400, 'invalid_filter', $filtri->errors()->first());
        }
        $scelti = $filtri->validated();

        return $this->elenco($request, 'verbali', $this->query($request)
            ->when($scelti['anno'] ?? null, fn (Builder $q, mixed $anno) => $q->dellAnno((int) $anno))
            ->when($scelti['tipo_riunione'] ?? null, fn (Builder $q, mixed $tipo) => $q->where('tipo_riunione', $tipo))
            ->when(isset($scelti['approvato']), fn (Builder $q) => $q->where('approvato', $scelti['approvato'] === '1')),
            $this->riga(...));
    }

    /**
     * GET /api/v1/verbali/{id} — con gli allegati, senza il loro contenuto.
     *
     * @response array{success: bool, verbale: array{id: string, associazione_id: string, numero_completo: string|null, anno: int|null, numero: int|null, titolo: string, tipo_riunione: string, data_riunione: string, approvato: bool, data_approvazione: string|null, firme_previste: int, firme_raccolte: int, pdf_disponibile: bool, created_at: string|null, updated_at: string|null, allegati: list<array{id: int, nome: string, dimensione: int, sha256: string|null}>}}
     */
    public function show(Request $request, string $id, FirmaVerbale $firme): JsonResponse
    {
        $verbale = $this->query($request)->find($id);
        if ($verbale === null) {
            return $this->nonTrovato();
        }
        $dimensioni = $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI)->mapWithKeys(fn (Media $m): array => [(int) $m->id => (int) $m->size]);
        // L'impronta è quella del file che si scarica, calcolata adesso
        $allegati = array_map(fn (array $a): array => ['id' => $a['id'], 'nome' => $a['nome'], 'dimensione' => $dimensioni[$a['id']] ?? 0, 'sha256' => $a['impronta']], $firme->contenuto($verbale)['allegati']);

        return response()->json(['success' => true, 'verbale' => $this->riga($verbale) + ['allegati' => $allegati]]);
    }

    /** GET /api/v1/verbali/{id}/pdf — generato adesso, con firme e codice di verifica se ci sono. */
    public function pdf(Request $request, string $id, PdfVerbale $pdf): JsonResponse|Response
    {
        $verbale = $this->definitivo($request, $id);
        if ($verbale instanceof JsonResponse) {
            return $verbale;
        }
        $risposta = $pdf->scarica($verbale, conAllegati: true);
        $this->registraScarico($request, $verbale, 'PDF del verbale scaricato');

        return $risposta->withHeaders($this->intestazioniFile('application/pdf'));
    }

    /** GET /api/v1/verbali/{id}/allegati/{allegato} */
    public function allegato(Request $request, string $id, int $allegato): JsonResponse|StreamedResponse
    {
        $verbale = $this->definitivo($request, $id);
        if ($verbale instanceof JsonResponse) {
            return $verbale;
        }
        $risposta = $this->flusso($verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI)->firstWhere('id', $allegato));
        if ($risposta === null) {
            return $this->apiError(404, 'not_found', 'Allegato non trovato.');
        }
        $this->registraScarico($request, $verbale, 'Allegato del verbale scaricato');

        return $risposta;
    }

    private function definitivo(Request $request, string $id): Verbale|JsonResponse
    {
        $verbale = $this->query($request)->find($id);

        return match (true) {
            $verbale === null => $this->nonTrovato(),
            ! $verbale->definitivo() => $this->apiError(409, 'verbale_not_final', 'Il verbale non è ancora approvato né firmato da tutti.'),
            default => $verbale,
        };
    }

    private function nonTrovato(): JsonResponse
    {
        return $this->apiError(404, 'not_found', 'Verbale non trovato.');
    }

    /** @return Builder<Verbale> */
    private function query(Request $request): Builder
    {
        return $this->visibili(Verbale::allTenants(), $this->apiClient($request))->with(['firmatari' => fn ($q) => $q->withoutGlobalScopes()]);
    }

    /** @return array<string, mixed> */
    private function riga(Verbale $verbale): array
    {
        return [
            'id' => $verbale->id,
            'associazione_id' => $verbale->associazione_id,
            'numero_completo' => $verbale->numero_completo,
            'anno' => $verbale->anno,
            'numero' => $verbale->numero,
            'titolo' => $verbale->titolo,
            'tipo_riunione' => $verbale->tipo_riunione,
            'data_riunione' => $verbale->data_riunione->toDateString(),
            'approvato' => (bool) $verbale->approvato,
            'data_approvazione' => $verbale->data_approvazione?->toDateString(),
            'firme_previste' => $verbale->firmatari->count(),
            'firme_raccolte' => $verbale->firmatari->whereNotNull('firmato_at')->count(),
            'pdf_disponibile' => $verbale->definitivo(),
            'created_at' => $verbale->created_at?->toIso8601String(),
            'updated_at' => $verbale->updated_at?->toIso8601String(),
        ];
    }
}
