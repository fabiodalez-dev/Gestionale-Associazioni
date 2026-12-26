<?php

namespace App\Services\Iscrizioni;

use RuntimeException;

/**
 * Errore di dominio del flusso di iscrizione socio dal frontend pubblico.
 *
 * Il messaggio è in italiano e pensato per essere mostrato all'utente
 * (il controller lo riporta come errore di validazione, niente stack trace).
 */
class IscrizioneException extends RuntimeException
{
    /** Codice di confermaNonValida(): il link ha una pagina sua. */
    public const LINK_NON_VALIDO = 1;

    /** Chi conferma ha già una domanda in attesa o è già socio: anche qui una pagina sua. */
    public const GIA_PRESENTE = 2;

    public static function iscrizioniChiuse(): self
    {
        return new self(__('Le iscrizioni a questa associazione non sono aperte.'));
    }

    public static function giaSocio(): self
    {
        return new self(__('Il tuo account è già collegato a un socio.'));
    }

    public static function emailGiaSocio(): self
    {
        return new self(__('Risulta già un socio con questa email: se sei tu, contatta l\'associazione oppure accedi al tuo account.'), self::GIA_PRESENTE);
    }

    public static function richiestaGiaInAttesa(): self
    {
        return new self(__('Hai già una richiesta di iscrizione in attesa di approvazione.'), self::GIA_PRESENTE);
    }

    /**
     * Link di conferma dell'email (iscrizione da ospite) scaduto, già usato o inesistente.
     */
    public static function confermaNonValida(): self
    {
        return new self(__('Il link di conferma non è più valido (scaduto o già usato): se la richiesta non è arrivata, compila di nuovo il modulo.'), self::LINK_NON_VALIDO);
    }

    public static function richiestaGiaGestita(): self
    {
        return new self(__('Questa richiesta di iscrizione è già stata gestita.'));
    }

    public static function socioPreiscrittoMancante(): self
    {
        return new self(__('Il socio preiscritto collegato alla richiesta non esiste più.'));
    }

    public static function schedaNonInAttesa(string $stato): self
    {
        return new self("La scheda collegata ora è «{$stato}»: per rifiutare la domanda riportala prima «In Attesa».");
    }

    public static function accountGiaCollegato(): self
    {
        return new self(__('L\'account della richiesta è già collegato a un altro socio.'));
    }

    /**
     * Firma o certificato del modulo pubblico (modalità ASD/SSD) non più
     * sul disco, o copiati a metà: l'iscrizione non si registra senza.
     */
    public static function allegatoNonDisponibile(): self
    {
        return new self(__('Non è stato possibile recuperare la firma o il certificato medico inviati con il modulo: compila di nuovo il modulo.'));
    }
}
