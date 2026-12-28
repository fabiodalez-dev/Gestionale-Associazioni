<?php

namespace App\Http\Controllers\Auth;

use App\Services\Accesso\AccessoOidc;

/** Accesso con il provider OpenID Connect dell'organizzazione (#304). */
class AccessoOidcController extends AccessoEsternoController
{
    public function __construct(AccessoOidc $oidc)
    {
        parent::__construct($oidc);
    }
}
