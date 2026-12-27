<?php

namespace App\Support;

use Illuminate\Http\Response;

/**
 * Passaggio alla pagina di pagamento di Stripe, PayPal o Satispay dopo
 * l'invio di un modulo. Una pagina e non un reindirizzamento: la CSP
 * (form-action 'self') vale anche per i passaggi dopo l'invio, e Chrome
 * bloccherebbe quello verso un altro sito.
 */
class VersoIlPagamento
{
    public static function pagina(string $indirizzo): Response
    {
        return response()->view('pagamento.prosegui', ['prosegui' => $indirizzo], 200, ['Cache-Control' => 'no-store']);
    }
}
