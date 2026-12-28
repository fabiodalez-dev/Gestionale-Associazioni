<?php

namespace App\Http\Controllers\Auth;

use App\Services\Accesso\AccessoGoogle;

/** Accesso con Google Workspace (#210). */
class AccessoGoogleController extends AccessoEsternoController
{
    public function __construct(AccessoGoogle $google)
    {
        parent::__construct($google);
    }
}
