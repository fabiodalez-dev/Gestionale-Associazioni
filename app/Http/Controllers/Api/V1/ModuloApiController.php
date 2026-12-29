<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Controller;
use App\Models\ModuloOnline;
use App\Models\RispostaModulo;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST API v1 — moduli online e risposte, in sola lettura (permesso moduli.risposte:read, #325). */
class ModuloApiController extends Controller
{
    use ElencoApi;

    /**
     * GET /api/v1/moduli — lista paginata con le domande e il numero di risposte.
     *
     * @response array{success: bool, total: int, page: int, limit: int, moduli: list<array{id: string, associazione_id: string, titolo: string, accesso: string, pubblicato: bool, campi: list<array{id: string, etichetta: string, tipo: string, obbligatorio: bool}>, risposte: int, created_at: string|null}>}
     */
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        return $this->elenco($request, 'moduli', ModuloOnline::allTenants()->withCount(['risposte' => fn (Builder $q) => $this->conservate($q)]), fn (ModuloOnline $m): array => [
            'id' => $m->id,
            'associazione_id' => $m->associazione_id,
            'titolo' => $m->titolo,
            'accesso' => $m->accesso,
            'pubblicato' => (bool) $m->pubblicato,
            'campi' => array_map(fn (array $c): array => ['id' => $c['id'], 'etichetta' => $c['etichetta'], 'tipo' => $c['tipo'], 'obbligatorio' => (bool) $c['obbligatorio']], $m->campi ?? []),
            'risposte' => (int) $m->getAttribute('risposte_count'),
            'created_at' => $m->created_at?->toIso8601String(),
        ]);
    }

    /**
     * GET /api/v1/moduli/{id}/risposte — lista paginata delle risposte ancora conservate.
     *
     * @response array{success: bool, total: int, page: int, limit: int, risposte: list<array{id: string, modulo_id: string, socio_id: string|null, dati: list<array{id: string, etichetta: string, tipo: string, valore: mixed}>, elimina_il: string, created_at: string|null}>}
     */
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function risposte(Request $request, string $id): JsonResponse
    {
        $modulo = $this->visibili(ModuloOnline::allTenants(), $this->apiClient($request))->whereKey($id)->first();

        return $modulo === null ? $this->apiError(404, 'not_found', 'Modulo non trovato.')
            : $this->elenco($request, 'risposte', $this->conservate(RispostaModulo::allTenants())->where('modulo_id', $modulo->id), $this->riga(...));
    }

    /**
     * GET /api/v1/moduli/{id}/risposte/{risposta}
     *
     * @response array{success: bool, risposta: array{id: string, modulo_id: string, socio_id: string|null, dati: list<array{id: string, etichetta: string, tipo: string, valore: mixed}>, elimina_il: string, created_at: string|null}}
     */
    public function risposta(Request $request, string $id, string $risposta): JsonResponse
    {
        $trovata = $this->conservate($this->visibili(RispostaModulo::allTenants(), $this->apiClient($request)))
            ->where('modulo_id', $id)->whereKey($risposta)->first();

        return $trovata === null ? $this->apiError(404, 'not_found', 'Risposta non trovata o non più conservata.')
            : response()->json(['success' => true, 'risposta' => $this->riga($trovata)]);
    }

    /**
     * La pulizia passa una volta al giorno: una risposta scaduta non esce già prima.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private function conservate(Builder $query): Builder
    {
        return $query->withoutGlobalScope('associazione')->where('elimina_il', '>', now());
    }

    /**
     * Di un file c'è il nome, di una firma chi ha firmato.
     *
     * @return array<string, mixed>
     */
    private function riga(RispostaModulo $risposta): array
    {
        $dati = [];
        foreach ($risposta->dati ?? [] as $campo => $voce) {
            $dati[] = ['id' => (string) $campo, 'etichetta' => $voce['etichetta'], 'tipo' => $voce['tipo'], 'valore' => $voce['valore']];
        }

        return [
            'id' => $risposta->id,
            'modulo_id' => $risposta->modulo_id,
            'socio_id' => $risposta->socio_id,
            'dati' => $dati,
            'elimina_il' => $risposta->elimina_il->toIso8601String(),
            'created_at' => $risposta->created_at?->toIso8601String(),
        ];
    }
}
