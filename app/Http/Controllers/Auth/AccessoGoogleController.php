<?php

namespace App\Http\Controllers\Auth;

use App\Services\Accesso\AccessoGoogle;
use App\Services\Accesso\SenzaPassword;

/** Accesso con Google Workspace (#210). */
class AccessoGoogleController extends AccessoEsternoController
{
    public function __construct(AccessoGoogle $google, SenzaPassword $senzaPassword)
    {
        parent::__construct($google, $senzaPassword);
    }
}
