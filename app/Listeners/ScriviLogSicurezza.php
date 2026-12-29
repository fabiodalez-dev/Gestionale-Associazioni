<?php

namespace App\Listeners;

use App\Http\Requests\AreaSoci\LoginSocioRequest;
use App\Http\Requests\FrontendPubblico\LoginAccountRequest;
use App\Services\Accesso\LogSicurezza;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Events\Dispatcher;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Spatie\Honeypot\Events\SpamDetectedEvent;

/** Traduce in righe del log di sicurezza gli eventi che hanno già un nome. */
class ScriviLogSicurezza
{
    public function loginFallito(Failed $evento): void
    {
        LogSicurezza::scrivi('login_fallito', $evento->guard);
    }

    public function blocco(Lockout $evento): void
    {
        LogSicurezza::scrivi('lockout', match (true) {
            $evento->request instanceof LoginSocioRequest => 'socio',
            $evento->request instanceof LoginAccountRequest => 'account',
            default => 'web',
        });
    }

    public function codiceErrato(): void
    {
        LogSicurezza::scrivi('two_factor_fallita', 'web');
    }

    public function honeypot(): void
    {
        LogSicurezza::scrivi('honeypot');
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $eventi): array
    {
        return [
            Failed::class => 'loginFallito',
            Lockout::class => 'blocco',
            TwoFactorAuthenticationFailed::class => 'codiceErrato',
            SpamDetectedEvent::class => 'honeypot',
        ];
    }
}
