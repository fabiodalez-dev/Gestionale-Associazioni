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
    public static function iscrizioniChiuse(): self
    {
        return new self('Le iscrizioni a questa associazione non sono aperte.');
    }

    public static function giaSocio(): self
    {
        return new self('Il tuo account è già collegato a un socio.');
    }

    public static function emailGiaSocio(): self
    {
        return new self("Risulta già un socio con questa email: se sei tu, contatta l'associazione oppure accedi al tuo account.");
    }

    public static function richiestaGiaInAttesa(): self
    {
        return new self('Hai già una richiesta di iscrizione in attesa di approvazione.');
    }

    /**
     * Link di conferma dell'email (iscrizione da ospite) scaduto, già usato o inesistente.
     */
    public static function confermaNonValida(): self
    {
        return new self('Il link di conferma non è più valido (scaduto o già usato): se la richiesta non è arrivata, compila di nuovo il modulo.');
    }

    public static function richiestaGiaGestita(): self
    {
        return new self('Questa richiesta di iscrizione è già stata gestita.');
    }

    public static function socioPreiscrittoMancante(): self
    {
        return new self('Il socio preiscritto collegato alla richiesta non esiste più.');
    }

    public static function accountGiaCollegato(): self
    {
        return new self('L\'account della richiesta è già collegato a un altro socio.');
    }

    public static function certificatoNonRegistrabile(): self
    {
        return new self('Non c\'è un certificato da registrare per questa richiesta (già registrato, o richiesta non approvata).');
    }

    public static function certificatoMancante(): self
    {
        return new self('Il file del certificato medico caricato con la richiesta non si trova più sul server: nulla è stato salvato. Se il problema resta, rifiuta la richiesta e chiedi di ripetere l\'iscrizione.');
    }

    public static function certificatoNonCopiato(): self
    {
        return new self('Il certificato medico non è stato copiato tra i documenti del socio: nulla è stato salvato, riprova.');
    }
}
