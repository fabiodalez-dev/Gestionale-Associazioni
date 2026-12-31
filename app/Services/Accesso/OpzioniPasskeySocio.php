<?php

namespace App\Services\Accesso;

use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Passkeys;
use Webauthn\PublicKeyCredentialRpEntity;

/** Il telefono mostra il nome del gestionale: il pacchetto lo lascia vuoto. */
class OpzioniPasskeySocio extends GenerateRegistrationOptions
{
    protected function relyingParty(): PublicKeyCredentialRpEntity
    {
        return PublicKeyCredentialRpEntity::create((string) config('app.name'), Passkeys::relyingPartyId());
    }
}
