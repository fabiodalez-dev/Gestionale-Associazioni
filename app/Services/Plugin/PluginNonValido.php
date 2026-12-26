<?php

namespace App\Services\Plugin;

use RuntimeException;

/** Il plugin non si può accendere: il messaggio lo legge il super admin. */
class PluginNonValido extends RuntimeException {}
