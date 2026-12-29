<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Controller;
use App\Models\Donazione;
use App\Models\Utente;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST API v1 — donazioni, in sola lettura (permesso donazioni:read, #325). */
class DonazioneApiController extends Controller
{
    use ElencoApi;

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
