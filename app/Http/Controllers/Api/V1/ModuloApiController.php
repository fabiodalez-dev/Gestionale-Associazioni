<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Api\V1\Concerns\FileApi;
use App\Http\Controllers\Controller;
use App\Models\ModuloOnline;
use App\Models\RispostaModulo;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** REST API v1 — moduli online e risposte, in sola lettura (permesso moduli.risposte:read, #325). */
class ModuloApiController extends Controller
{
    use ElencoApi;
    use FileApi;

    /**
     * GET /api/v1/moduli — lista paginata con le domande e il numero di risposte.
     *
     * @response array{success: bool, total: int, page: int, limit: int, moduli: list<array{id: string, associazione_id: string, titolo: string, accesso: string, pubblicato: bool, istruttoria: bool, campi: list<array{id: string, etichetta: string, tipo: string, obbligatorio: bool}>, risposte: int, created_at: string|null}>}
     */
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        return $this->elenco($request, 'moduli', ModuloOnline::allTenants(), $this->rigaModulo(...));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $modulo = $this->modulo($request, $id);

        return $modulo === null ? $this->apiError(404, 'not_found', 'Modulo non trovato.')
            : response()->json(['success' => true, 'modulo' => $this->rigaModulo($modulo)]);
    }

    /** @return array<string, mixed> */
    private function rigaModulo(ModuloOnline $m): array
    {
        return [
            'id' => $m->id,
            'associazione_id' => $m->associazione_id,
            'titolo' => $m->titolo,
            'accesso' => $m->accesso,
            'pubblicato' => (bool) $m->pubblicato,
            'istruttoria' => (bool) $m->istruttoria,
            'campi' => array_map(fn (array $c): array => ['id' => $c['id'], 'etichetta' => $c['etichetta'], 'tipo' => $c['tipo'], 'obbligatorio' => (bool) $c['obbligatorio']], $m->campi ?? []),
            'risposte' => $m->risposteConservate()->count(),
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    /**
     * GET /api/v1/moduli/{id}/risposte — lista paginata delle risposte ancora conservate.
     *
     * @response array{success: bool, total: int, page: int, limit: int, risposte: list<array{id: string, modulo_id: string, socio_id: string|null, stato: string|null, progetto_id: string|null, protocollo_id: string|null, dati: list<array{id: string, etichetta: string, tipo: string, valore: mixed}>, allegati: list<array{id: int, campo: string|null, nome: string, tipo: string|null, dimensione: int}>, elimina_il: string, created_at: string|null}>}
     */
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    #[QueryParameter('stato', 'Stato della risposta in istruttoria', type: 'string')]
    public function risposte(Request $request, string $id): JsonResponse
    {
        $modulo = $this->modulo($request, $id);

        if ($modulo === null) {
            return $this->apiError(404, 'not_found', 'Modulo non trovato.');
        }

        $filtri = $request->validate(['stato' => ['sometimes', 'required', Rule::in(array_keys(RispostaModulo::STATI))]]);
        $risposte = $modulo->risposteConservate()->with('media')->getQuery();
        if (isset($filtri['stato'])) {
            $risposte->where('stato', $filtri['stato']);
        }

        return $this->elenco($request, 'risposte', $risposte, $this->riga(...));
    }

    /**
     * GET /api/v1/moduli/{id}/risposte/{risposta}
     *
     * @response array{success: bool, risposta: array{id: string, modulo_id: string, socio_id: string|null, stato: string|null, progetto_id: string|null, protocollo_id: string|null, dati: list<array{id: string, etichetta: string, tipo: string, valore: mixed}>, allegati: list<array{id: int, campo: string|null, nome: string, tipo: string|null, dimensione: int}>, elimina_il: string, created_at: string|null}}
     */
    public function risposta(Request $request, string $id, string $risposta): JsonResponse
    {
        $trovata = $this->modulo($request, $id)?->risposteConservate()->whereKey($risposta)->first();

        return $trovata === null ? $this->apiError(404, 'not_found', 'Risposta non trovata o non più conservata.')
            : response()->json(['success' => true, 'risposta' => $this->riga($trovata)]);
    }

    /** GET /api/v1/moduli/{id}/risposte/{risposta}/allegati/{allegato} — file caricato o immagine di una firma. */
    public function allegato(Request $request, string $id, string $risposta, int $allegato): JsonResponse|StreamedResponse
    {
        $trovata = $this->modulo($request, $id)?->risposteConservate()->whereKey($risposta)->first();
        $media = $trovata?->getMedia(RispostaModulo::COLLEZIONE_ALLEGATI)->firstWhere('id', $allegato);
        // Controllato prima: a risposta iniziata si potrebbe solo mandare un file vuoto
        if ($trovata === null || $media === null || ! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
            return $this->apiError(404, 'not_found', 'Allegato non trovato o non più conservato.');
        }
        $this->registraScarico($request, $trovata, 'Allegato di una risposta a un modulo scaricato');

        return response()->streamDownload(function () use ($media): void {
            $stream = $media->stream();
            fpassthru($stream);
            fclose($stream);
        }, AllegatiController::nomeAllegato($media), $this->intestazioniFile($media->mime_type ?: 'application/octet-stream'));
    }

    private function modulo(Request $request, string $id): ?ModuloOnline
    {
        return $this->visibili(ModuloOnline::allTenants(), $this->apiClient($request))->whereKey($id)->first();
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
            'stato' => $risposta->stato,
            'progetto_id' => $risposta->progetto_id,
            'protocollo_id' => $risposta->protocollo_id,
            'dati' => $dati,
            'allegati' => $risposta->getMedia(RispostaModulo::COLLEZIONE_ALLEGATI)->map(fn (Media $m): array => [
                'id' => $m->id, 'campo' => $m->getCustomProperty('campo'), 'nome' => AllegatiController::nomeAllegato($m), 'tipo' => $m->mime_type, 'dimensione' => (int) $m->size,
            ])->values()->all(),
            'elimina_il' => $risposta->elimina_il->toIso8601String(),
            'created_at' => $risposta->created_at?->toIso8601String(),
        ];
    }
}
