<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Services\ApiV1\ApiClientContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Elenchi e dettagli di sola lettura dell'API v1, limitati all'associazione della credenziale. */
trait ElencoApi
{
    use ApiV1Responses;

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query  senza lo scope dell'associazione
     * @return Builder<T>
     */
    private function visibili(Builder $query, ApiClientContext $client): Builder
    {
        return $query->when(! $client->isGlobale(), fn (Builder $q) => $q->where($q->qualifyColumn('associazione_id'), $client->associazioneId));
    }

    /**
     * Pagina dalla voce più recente; con una chiave globale si può chiedere una sola associazione.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query  senza lo scope dell'associazione
     * @param  Closure(T): array<string, mixed>  $riga
     */
    private function elenco(Request $request, string $nome, Builder $query, Closure $riga): JsonResponse
    {
        ['page' => $page, 'limit' => $limit] = $this->paginazione($request);
        $associazioneId = $request->query('associazione_id');
        $filtro = $this->apiClient($request)->filtroAssociazione(is_string($associazioneId) ? $associazioneId : null);
        $query->when($filtro, fn (Builder $q) => $q->where($q->qualifyColumn('associazione_id'), $filtro));
        $totale = (clone $query)->count();

        return response()->json([
            'success' => true, 'total' => $totale, 'page' => $page, 'limit' => $limit,
            $nome => $query->latest()->orderBy('id')->forPage($page, $limit)->get()->map($riga)->values(),
        ]);
    }

    /** Lo stato chiesto, null se non c'è, o l'errore da restituire. @param list<string> $ammessi */
    private function stato(Request $request, array $ammessi): string|JsonResponse|null
    {
        $stato = $request->query('stato');

        return $stato === null || (is_string($stato) && in_array($stato, $ammessi, true)) ? $stato
            : $this->apiError(400, 'invalid_stato', 'Valore di stato non valido. Ammessi: '.implode(', ', $ammessi).'.');
    }
}
