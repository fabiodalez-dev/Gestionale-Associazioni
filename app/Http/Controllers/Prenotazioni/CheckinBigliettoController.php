<?php

namespace App\Http\Controllers\Prenotazioni;

use App\Http\Controllers\Controller;
use App\Http\Requests\Prenotazioni\CheckinBigliettoRequest;
use App\Models\Utente;
use App\Services\Prenotazioni\CheckinBigliettoService;
use Illuminate\Http\JsonResponse;

/**
 * Check-in dei biglietti (prenotazioni) dallo scanner admin. La logica
 * (posti da far entrare, già utilizzato, stati non validi) sta in
 * CheckinBigliettoService, condivisa con l'importazione da file (#66).
 *
 * Il lookup usa il global scope tenant (BelongsToAssociazione): un biglietto
 * di un'altra associazione risulta semplicemente non trovato (404).
 */
class CheckinBigliettoController extends Controller
{
    public function __invoke(CheckinBigliettoRequest $request, CheckinBigliettoService $checkin): JsonResponse
    {
        $dati = $request->validated();

        $esito = $checkin->registra(
            ['qr_token' => $dati['qr_token'] ?? null, 'codice' => $dati['codice'] ?? null],
            $dati['evento_id'] ?? null,
            self::idUtente($request->user()?->getAuthIdentifier()),
            // Certificato medico (modalità ASD): motivo e avvisi solo a chi vede il socio
            $request->user() instanceof Utente ? $request->user() : null,
        );

        return response()->json($esito->corpo, $esito->stato);
    }

    private static function idUtente(mixed $id): ?string
    {
        return $id === null ? null : (string) $id;
    }
}
