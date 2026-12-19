<?php

namespace App\Services\CentriEstivi;

use RuntimeException;

/**
 * Iscrizione a un centro estivo respinta (#112): posti esauriti, socio già
 * iscritto, quota già pagata… Il messaggio è per l'operatore.
 */
class IscrizioneCentroEstivoException extends RuntimeException {}
