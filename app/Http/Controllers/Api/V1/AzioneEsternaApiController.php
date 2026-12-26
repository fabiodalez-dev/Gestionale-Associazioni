<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiV1Responses;
use App\Http\Controllers\Controller;
use App\Services\ApiV1\AzioniEsterne;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Verifica del gettone di un'azione esterna.
 */
class AzioneEsternaApiController extends Controller
{
    use ApiV1Responses;

    private const ERRORI = [
        'gettone_non_valido' => 'Gettone non valido per questa azione.',
        'gettone_usato' => 'Gettone già usato.',
        'gettone_scaduto' => 'Gettone scaduto.',
    ];

    /**
     * Consuma il gettone ricevuto con la richiesta firmata: la prima verifica
     * passa, le altre no.
     */
    public function verifica(Request $request, AzioniEsterne $servizio): JsonResponse
    {
        $gettone = $request->input('gettone');
        $azione = $request->input('azione_id');
        if (! is_string($gettone) || $gettone === '' || ! is_string($azione) || ! $this->isUuid($azione)) {
            return $this->apiError(400, 'missing_gettone', 'Servono "gettone" e "azione_id".');
        }

        $chiamata = $servizio->verifica($gettone, $azione, $this->apiClient($request)->filtroAssociazione(null));
        if (is_string($chiamata)) {
            return $this->apiError(403, $chiamata, self::ERRORI[$chiamata] ?? 'Gettone rifiutato.');
        }

        return response()->json([
            'success' => true,
            'chiamata_id' => $chiamata->id,
            'azione_id' => $chiamata->azione_id,
            'associazione_id' => $chiamata->associazione_id,
            'operatore_id' => $chiamata->utente_id,
            'origine' => $chiamata->origine,
            'numero_soci' => $chiamata->numero_soci,
        ]);
    }
}
