<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Controller;
use App\Models\Annuncio;
use App\Support\OraItaliana;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST API v1 — annunci e convocazioni della bacheca, in sola lettura (permesso annunci:read, #412). */
class AnnuncioApiController extends Controller
{
    use ElencoApi;

    /**
     * GET /api/v1/annunci — lista paginata; pubblici=1 per un sito aperto a tutti.
     *
     * @response array{success: bool, total: int, page: int, limit: int, annunci: list<array{id: string, associazione_id: string, titolo: string, tipo: string, corpo_html: string, pubblicato: bool, pubblicato_dal: string|null, pubblicato_al: string|null, in_evidenza: bool, solo_soci: bool, evento_id: string|null, data_assemblea: string|null, luogo_assemblea: string|null, ordine_del_giorno: string|null, updated_at: string|null}>}
     */
    #[QueryParameter('pubblici', '1: solo quelli visibili adesso e aperti a tutti', type: 'int')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        // Un valore non capito darebbe anche bozze e annunci riservati a chi li mostra a tutti
        $pubblici = filter_var($request->query('pubblici', '0'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($pubblici === null) {
            return $this->apiError(400, 'invalid_filter', 'Valore di pubblici non valido. Ammessi: 1, 0, true, false.');
        }

        return $this->elenco($request, 'annunci', Annuncio::allTenants()->when($pubblici, fn (Builder $q) => $q->pubblici()), $this->riga(...));
    }

    /**
     * GET /api/v1/annunci/{id}
     *
     * @response array{success: bool, annuncio: array{id: string, associazione_id: string, titolo: string, tipo: string, corpo_html: string, pubblicato: bool, pubblicato_dal: string|null, pubblicato_al: string|null, in_evidenza: bool, solo_soci: bool, evento_id: string|null, data_assemblea: string|null, luogo_assemblea: string|null, ordine_del_giorno: string|null, updated_at: string|null}}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $annuncio = $this->visibili(Annuncio::allTenants(), $this->apiClient($request))->whereKey($id)->first();

        return $annuncio === null ? $this->apiError(404, 'not_found', 'Annuncio non trovato.')
            : response()->json(['success' => true, 'annuncio' => $this->riga($annuncio)]);
    }

    /** @return array<string, mixed> */
    private function riga(Annuncio $annuncio): array
    {
        $conFuso = fn (?\DateTimeInterface $data): ?string => $data === null ? null : OraItaliana::istante($data)->toIso8601String();

        return [
            'id' => $annuncio->id,
            'associazione_id' => $annuncio->associazione_id,
            'titolo' => $annuncio->titolo,
            'tipo' => $annuncio->tipo,
            // Lo stesso HTML ripulito della bacheca, senza gli stili delle email
            'corpo_html' => $annuncio->corpoHtmlPerPagina(),
            'pubblicato' => $annuncio->isPubblicato(),
            'pubblicato_dal' => $conFuso($annuncio->pubblicato_dal),
            'pubblicato_al' => $conFuso($annuncio->pubblicato_al),
            'in_evidenza' => $annuncio->in_evidenza,
            'solo_soci' => $annuncio->solo_soci,
            'evento_id' => $annuncio->evento_id,
            'data_assemblea' => $conFuso($annuncio->data_assemblea),
            'luogo_assemblea' => $annuncio->luogo_assemblea,
            'ordine_del_giorno' => $annuncio->ordine_del_giorno,
            'updated_at' => $annuncio->updated_at?->toIso8601String(),
        ];
    }
}
