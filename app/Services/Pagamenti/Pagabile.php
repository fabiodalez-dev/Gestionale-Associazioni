<?php

namespace App\Services\Pagamenti;

/**
 * Entità incassabile via gateway (Stripe/PayPal): oggi Quota e Prenotazione.
 *
 * I gateway lavorano SOLO su questa astrazione; la correlazione del webhook
 * avviene tramite:
 * - Stripe → metadata {tipo, pagabile_id, associazione_id, quota_id solo se tipo=quota};
 * - PayPal → custom_id ("prenotazione:{uuid}" per le prenotazioni,
 *   UUID nudo per le quote — retrocompatibilità con le sessioni legacy in volo).
 * L'account che paga, se noto, viaggia in metadata.pagato_da e nel suffisso
 * del custom_id (CustomIdPayPal).
 */
interface Pagabile
{
    public const TIPO_QUOTA = 'quota';

    public const TIPO_PRENOTAZIONE = 'prenotazione';

    public const TIPO_DONAZIONE = 'donazione';

    /** Acconto o saldo di una prenotazione. */
    public const TIPO_PAGAMENTO_PRENOTAZIONE = 'pagamento_prenotazione';

    /** Più quote in un pagamento solo. */
    public const TIPO_CUMULATIVO = 'cumulativo';

    /**
     * Id (UUID) dell'entità da pagare.
     */
    public function getPagabileId(): string;

    /**
     * Tipo di pagabile: self::TIPO_QUOTA o self::TIPO_PRENOTAZIONE.
     */
    public function getPagabileTipo(): string;

    /**
     * Tenant proprietario (lookup config gateway per-associazione).
     */
    public function getAssociazioneId(): string;

    /**
     * Importo totale da incassare (EUR o valuta del tenant).
     */
    public function getImporto(): float;

    /**
     * Riga descrittiva mostrata sul checkout del gateway.
     */
    public function getDescrizioneRiga(): string;

    /**
     * Email del pagatore (precompila il checkout), null se non disponibile.
     */
    public function getEmailPagatore(): ?string;

    /**
     * Account che sta pagando, null se non è noto (link pubblico, donazioni).
     */
    public function getPagatoreAccountId(): ?string;
}
