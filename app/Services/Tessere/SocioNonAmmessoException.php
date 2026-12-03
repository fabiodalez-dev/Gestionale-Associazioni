<?php

namespace App\Services\Tessere;

use App\Models\Socio;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Socio non identificato o non ammesso al check-in (IdentificaSocio):
 * porta il codice e lo stato HTTP della risposta JSON degli scanner.
 */
class SocioNonAmmessoException extends RuntimeException
{
    public const NON_TROVATO = 'socio_not_found';

    public const NON_ATTIVO = 'socio_not_active';

    public const TESSERA_NON_VALIDA = 'tessera_non_valida';

    /**
     * @param  Socio|null  $socio  il socio trovato ma non ammesso (non attivo, tessera non valida)
     */
    public function __construct(
        string $messaggio,
        public readonly string $codice,
        public readonly int $status,
        public readonly ?Socio $socio = null,
    ) {
        parent::__construct($messaggio);
    }

    /** Risposta JSON nel formato degli endpoint di check-in. */
    public function risposta(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => $this->getMessage(),
            'code' => $this->codice,
        ], $this->status);
    }
}
