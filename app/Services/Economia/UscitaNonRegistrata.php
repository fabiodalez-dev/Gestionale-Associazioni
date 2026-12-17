<?php

namespace App\Services\Economia;

use RuntimeException;

/**
 * L'uscita in prima nota di un pagamento non è stata salvata (per esempio
 * per un lock wait timeout): chi la riceve annulla anche il pagamento.
 */
final class UscitaNonRegistrata extends RuntimeException {}
