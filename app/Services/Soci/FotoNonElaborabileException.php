<?php

namespace App\Services\Soci;

use RuntimeException;

/** La foto del socio non si può elaborare (formato, dimensioni, memoria). */
class FotoNonElaborabileException extends RuntimeException {}
