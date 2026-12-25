<?php

namespace App\Services\Accesso;

use RuntimeException;

/** Accesso o collegamento con Google rifiutato: il messaggio è per la persona. */
class AccessoGoogleNegato extends RuntimeException {}
