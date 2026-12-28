<?php

namespace App\Services\Accesso;

use RuntimeException;

/** Accesso o collegamento con un servizio esterno rifiutato: il messaggio è per la persona. */
class AccessoEsternoNegato extends RuntimeException {}
