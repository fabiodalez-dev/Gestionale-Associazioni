<?php

namespace App\Listeners;

use App\Models\Accesso;
use App\Models\Utente;
use App\Services\Accesso\SessioniStaff;
use App\Support\AccountTentativoAccesso;
use Closure;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Audit accessi (f.25 del piano "Gestione 2"): subscriber sugli eventi di
 * autenticazione di TUTTE le guard ('web', 'socio', 'account') che scrive
 * una riga in `accessi` per ogni Login, Failed e Logout.
 *
 * Best-effort by design: un errore di scrittura dell'audit non deve MAI
 * bloccare il flusso di autenticazione (try/catch con log applicativo).
 */
class RegistraAccesso
{
    public function registraLogin(Login $event): void
    {
        // Prima di scrivere la riga: il dispositivo si cerca negli accessi già fatti
        $this->dispositivo(fn (SessioniStaff $sessioni, Utente $utente) => $sessioni->apri(request(), $utente, $event->remember), $event);
        $this->registra($event->guard, $event->user, Accesso::ESITO_LOGIN);
    }

    public function registraFallito(Failed $event): void
    {
        // Fortify emette Failed con utente nullo anche a password errata su
        // un'email esistente: l'account si risolve dal provider della guard,
        // così tenant e morph restano noti e l'admin vede il tentativo nel suo audit.
        $emailTentata = AccountTentativoAccesso::emailNormalizzata($event->credentials['email'] ?? null) ?: null;

        $this->registra($event->guard, AccountTentativoAccesso::risolvi($event), Accesso::ESITO_FALLITO, $emailTentata);
    }

    public function registraLogout(Logout $event): void
    {
        $this->dispositivo(fn (SessioniStaff $sessioni, Utente $utente) => $sessioni->esci(request(), $utente), $event);
        $this->registra($event->guard, $event->user, Accesso::ESITO_LOGOUT);
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'registraLogin',
            Failed::class => 'registraFallito',
            Logout::class => 'registraLogout',
        ];
    }

    /** @param  Closure(SessioniStaff, Utente): void  $azione */
    private function dispositivo(Closure $azione, Login|Logout $event): void
    {
        if ($event->guard !== 'web' || ! $event->user instanceof Utente) {
            return;
        }

        try {
            $azione(app(SessioniStaff::class), $event->user);
        } catch (\Throwable $e) {
            Log::warning('RegistraAccesso: dispositivo non registrato', ['errore' => $e->getMessage()]);
        }
    }

    protected function registra(string $guard, ?Authenticatable $user, string $esito, ?string $emailTentata = null): void
    {
        try {
            $model = $user instanceof Model ? $user : null;

            Accesso::create([
                'associazione_id' => $model?->getAttribute('associazione_id'),
                'guard' => $guard,
                'autenticabile_type' => $model?->getMorphClass(),
                'autenticabile_id' => $model?->getKey(),
                'email_tentata' => $emailTentata ?? $model?->getAttribute('email'),
                'ip' => request()->ip(),
                'user_agent' => str(request()->userAgent() ?? '')->limit(490)->toString() ?: null,
                'esito' => $esito,
            ]);
        } catch (\Throwable $e) {
            // L'audit non deve mai impedire login/logout (es. tabella non
            // ancora migrata o DB momentaneamente non disponibile)
            Log::warning('RegistraAccesso: scrittura audit accessi fallita', [
                'guard' => $guard,
                'esito' => $esito,
                'errore' => $e->getMessage(),
            ]);
        }
    }
}
