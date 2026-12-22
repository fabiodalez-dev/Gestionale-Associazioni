<?php

namespace App\Http\Controllers\Quote\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Pagamenti\EsitoWebhook;
use App\Services\Pagamenti\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notifica di Satispay: una GET senza firma, con il solo identificativo del
 * pagamento. Lo stato si chiede a Satispay con la chiave dell'associazione.
 */
class SatispayWebhookController extends Controller
{
    public function __invoke(Request $request, string $associazione, PaymentService $pagamenti): JsonResponse
    {
        $id = $request->query('payment_id');
        if (! is_string($id) || preg_match('/^[A-Za-z0-9\-]{8,64}$/', $id) !== 1) {
            return response()->json(['error' => 'Invalid payment_id'], 400);
        }

        return match ($pagamenti->handleSatispay($associazione, $id)) {
            EsitoWebhook::OK => response()->json(['status' => 'ok']),
            EsitoWebhook::IGNORATO => response()->json(['status' => 'ignored']),
            EsitoWebhook::FALLITO => response()->json(['error' => 'Processing failed'], 400),
        };
    }
}
