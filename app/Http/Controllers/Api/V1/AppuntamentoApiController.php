<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Controller;
use App\Models\Appuntamento;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** REST API v1 — appuntamenti dei soci con la segreteria (permesso appuntamenti:read, #373). */
class AppuntamentoApiController extends Controller
{
    use ElencoApi;

    /**
     * GET /api/v1/appuntamenti — in ordine di ora; quelli disdetti solo se chiesti.
     *
     * @response array{success: bool, total: int, page: int, limit: int, appuntamenti: list<array{id: string, associazione_id: string, socio_id: string, da_tutore: bool, sede_id: string|null, sede: string|null, inizio: string, fine: string, motivo: string|null, disdetto_il: string|null, created_at: string|null}>}
     */
    #[QueryParameter('dal', 'Dal giorno (AAAA-MM-GG), compreso', type: 'string')]
    #[QueryParameter('al', 'Al giorno (AAAA-MM-GG), compreso', type: 'string')]
    #[QueryParameter('sede_id', 'Solo gli appuntamenti in questa sede', type: 'string')]
    #[QueryParameter('includi_disdetti', '1 per avere anche quelli disdetti', type: 'bool')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $filtri = Validator::make($request->query(), [
            'dal' => ['nullable', 'string', 'date_format:Y-m-d'],
            'al' => ['nullable', 'string', 'date_format:Y-m-d'],
            'sede_id' => ['nullable', 'uuid'],
            'includi_disdetti' => ['nullable', 'in:0,1,true,false'],
        ]);
        if ($filtri->fails()) {
            return $this->apiError(400, 'invalid_filter', $filtri->errors()->first());
        }
        $scelti = $filtri->validated();

        return $this->elenco($request, 'appuntamenti', $this->visibili(Appuntamento::allTenants(), $this->apiClient($request))
            ->with(['sede' => fn ($q) => $q->withoutGlobalScopes()])
            ->when($scelti['dal'] ?? null, fn (Builder $q, string $dal) => $q->where('inizio', '>=', $dal.' 00:00:00'))
            ->when($scelti['al'] ?? null, fn (Builder $q, string $al) => $q->where('inizio', '<', CarbonImmutable::parse($al)->addDay()->toDateTimeString()))
            ->when($scelti['sede_id'] ?? null, fn (Builder $q, string $sede) => $q->where('sede_id', $sede))
            ->when(! $request->boolean('includi_disdetti'), fn (Builder $q) => $q->whereNull('disdetto_il'))
            ->orderBy('inizio'), $this->riga(...));
    }

    /** @return array<string, mixed> */
    private function riga(Appuntamento $a): array
    {
        return [
            'id' => $a->id,
            'associazione_id' => $a->associazione_id,
            'socio_id' => $a->socio_id,
            'da_tutore' => $a->da_tutore,
            'sede_id' => $a->sede_id,
            'sede' => $a->sede?->nome,
            // Salvate come ora italiana senza fuso: fuori dal gestionale il fuso serve
            'inizio' => OraItaliana::istante($a->inizio)->toIso8601String(),
            'fine' => OraItaliana::istante($a->fine)->toIso8601String(),
            'motivo' => $a->motivo,
            'disdetto_il' => $a->disdetto_il?->toIso8601String(),
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }
}
