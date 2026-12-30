<?php

namespace Tests\Concerns;

use App\Models\Utente;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Mockery\MockInterface;

/** Verifica in due passaggi attiva, con un codice che vale sempre: 123456. */
trait CodiceDiVerificaFinto
{
    private function conCodice(Utente $utente): void
    {
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')
            ->andReturnUsing(fn (string $segreto, string $codice): bool => $codice === '123456'));
        $utente->forceFill(['two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();
    }
}
