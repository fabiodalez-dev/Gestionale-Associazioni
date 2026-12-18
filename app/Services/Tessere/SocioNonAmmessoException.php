<?php

namespace App\Services\Tessere;

use App\Models\Socio;
use App\Models\Utente;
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

    /** Certificato medico mancante o scaduto, con il controllo attivo (#83). */
    public const CERTIFICATO_NON_VALIDO = 'certificato_non_valido';

    /** Evento con carnet richiesto e nessun carnet valido del socio (#102). */
    public const CARNET_NON_VALIDO = 'carnet_non_valido';

    /** Rifiuto generico per chi non può vedere il socio (#74). */
    public const NON_CONSENTITO = 'checkin_non_consentito';

    public const MESSAGGIO_NON_CONSENTITO = 'Check-in non consentito per questo socio: rivolgiti alla segreteria.';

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

    /**
     * Il motivo preciso (stato del socio, tessera scaduta) va nascosto a chi
     * registra senza poter vedere il socio: l'addetto al check-in e il
     * volontario all'ingresso (#74) ricevono un rifiuto generico che non dice
     * se il socio è sospeso, radiato o con la tessera scaduta. "Non trovato"
     * non riguarda un socio identificato e resta com'è.
     */
    public function nascondeIlMotivoA(?Utente $operatore): bool
    {
        return $this->socio !== null && $operatore !== null && ! $operatore->can('view', $this->socio);
    }

    /**
     * Messaggio, codice e stato HTTP del rifiuto per questo operatore.
     *
     * @return array{error: string, code: string, status: int}
     */
    public function rifiutoPer(?Utente $operatore): array
    {
        if ($this->nascondeIlMotivoA($operatore)) {
            return ['error' => self::MESSAGGIO_NON_CONSENTITO, 'code' => self::NON_CONSENTITO, 'status' => 400];
        }

        return ['error' => $this->getMessage(), 'code' => $this->codice, 'status' => $this->status];
    }

    /** Risposta JSON nel formato degli endpoint di check-in, filtrata per l'operatore. */
    public function rispostaPer(?Utente $operatore): JsonResponse
    {
        $rifiuto = $this->rifiutoPer($operatore);

        return response()->json([
            'success' => false,
            'error' => $rifiuto['error'],
            'code' => $rifiuto['code'],
        ], $rifiuto['status']);
    }
}
