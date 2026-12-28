<?php

namespace App\Http\Controllers\Auth;

use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SoloSso;

/** Accesso con il provider OpenID Connect dell'organizzazione (#304). */
class AccessoOidcController extends AccessoEsternoController
{
    public function __construct(AccessoOidc $oidc, SenzaPassword $senzaPassword, SoloSso $soloSso)
    {
        parent::__construct($oidc, $senzaPassword, $soloSso);
    }
}
