<?php

namespace App\Services\Corsi;

use RuntimeException;

/**
 * Iscrizione a un corso non possibile (posti esauriti, socio già iscritto,
 * corso o piano non attivo, corso terminato): il messaggio è per l'operatore.
 */
class IscrizioneCorsoException extends RuntimeException {}
