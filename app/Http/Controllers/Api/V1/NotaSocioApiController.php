<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Models\NotaSocio;
use App\Models\Socio;
use App\Models\Utente;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** REST API v1 — note interne sulla scheda del socio (permessi soci.note:read / soci.note:write, #327). */
class NotaSocioApiController extends Controller
{
    use CorpoJson;
    use ElencoApi;

    /**
     * GET /api/v1/soci/{id}/note — lista paginata nell'ordine della scheda: prima le fissate, poi le più recenti.
     *
     * @response array{success: bool, total: int, page: int, limit: int, note: list<array{id: string, testo: string, fissata: bool, autore: string|null, created_at: string|null}>}
     */
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request, string $id): JsonResponse
    {
        $socio = $this->socio($request, $id);

        return $socio === null ? $this->apiError(404, 'not_found', 'Socio non trovato.')
            : $this->elenco($request, 'note', NotaSocio::allTenants()->where('socio_id', $socio->id)
                ->with(['autore' => fn ($q) => $q->withoutGlobalScopes()])->orderByDesc('fissata'), $this->riga(...));
    }

    /** POST /api/v1/soci/{id}/note — aggiunge una nota, senza toccare le altre. */
    public function store(Request $request, string $id): JsonResponse
    {
        $socio = $this->socio($request, $id);
        if ($socio === null) {
            return $this->apiError(404, 'not_found', 'Socio non trovato.');
        }
        if (! $socio->accettaNote()) {
            return $this->apiError(409, 'data_reduced', 'I dati di questo socio sono stati ridotti per le regole di conservazione: non si aggiungono note.');
        }
        $dati = $this->valida($this->pulisci($this->corpoJson($request)), [
            'testo' => ['required', 'string', 'max:5000'],
            'fissata' => ['sometimes', 'required', 'boolean'],
        ]);

        $utente = $request->attributes->get('api_utente');
        $credenziale = $this->apiClient($request)->credenziale;
        $nota = NotaSocio::create([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'autore_id' => $utente instanceof Utente ? $utente->id : null,
            'autore_etichetta' => $credenziale === null ? null : Str::limit($credenziale->etichetta(), 145),
            'testo' => $dati['testo'],
            'fissata' => (bool) ($dati['fissata'] ?? false),
        ]);
        $nota->setRelation('autore', $utente instanceof Utente ? $utente : null);

        return response()->json(['success' => true, 'nota' => $this->riga($nota)], 201);
    }

    private function socio(Request $request, string $id): ?Socio
    {
        return $this->visibili(Socio::allTenants(), $this->apiClient($request))->whereKey($id)->first();
    }

    /** @return array<string, mixed> */
    private function riga(NotaSocio $nota): array
    {
        return [
            'id' => $nota->id,
            'testo' => $nota->testo,
            'fissata' => (bool) $nota->fissata,
            'autore' => $nota->nomeAutore(),
            'created_at' => $nota->created_at?->toIso8601String(),
        ];
    }
}
