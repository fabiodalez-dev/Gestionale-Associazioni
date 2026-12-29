<?php

namespace App\Http\Controllers\Auth;

use App\Services\Accesso\AccessoGoogle;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SessioniStaff;
use App\Services\Accesso\SoloSso;

/** Accesso con Google Workspace (#210). */
class AccessoGoogleController extends AccessoEsternoController
{
    public function __construct(AccessoGoogle $google, SenzaPassword $senzaPassword, SoloSso $soloSso, SessioniStaff $sessioni)
    {
        parent::__construct($google, $senzaPassword, $soloSso, $sessioni);
    }
}
