<?php

namespace App\Console\Commands;

use App\Http\Middleware\EnsureSuperAdmin2fa;
use App\Models\Utente;
use App\Services\Accesso\ObbligoDoppioFattore;
use App\Services\Accesso\SoloSso;
use App\Services\Sistema\EnvEditor;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * Recupero dell'accesso di un amministratore da riga di comando (come
 * reset_credentials.php della vecchia app): senza email elenca gli
 * amministratori, con l'email genera un link di reimpostazione della password.
 * Con --azzera-2fa toglie invece l'autenticazione a due fattori (telefono
 * perso, codici di recupero finiti): al login successivo un super admin, o
 * chi deve usarla per scelta dell'associazione, viene riportato alla pagina
 * profilo per riattivarla.
 * Con --disattiva-solo-sso riapre il pannello alle password, se il provider SSO non funziona più.
 * Con --riattiva riattiva un super admin disattivato (per esempio dopo
 * l'eliminazione della sua associazione nelle versioni fino alla 0.5.2).
 */
class AdminRecuperaAccesso extends Command
{
    protected $signature = 'admin:recupera-accesso
        {email? : Email dell\'utente a cui generare il link}
        {--azzera-2fa : Disattiva l\'autenticazione a due fattori dell\'utente invece di generare il link}
        {--disattiva-solo-sso : Emergenza, se Google o il provider SSO non funziona: riaccende l\'accesso con password}
        {--riattiva : Riattiva un super admin disattivato invece di generare il link}';

    protected $description = 'Elenca gli amministratori, genera un link per reimpostare la password di un utente o ne azzera la 2FA';

    public function handle(): int
    {
        if ($this->option('disattiva-solo-sso')) {
            return $this->disattivaSoloSso();
        }

        $email = $this->argument('email');

        if (! is_string($email) || $email === '') {
            $amministratori = Utente::query()
                ->whereIn('ruolo', [Utente::RUOLO_SUPER_ADMIN, Utente::RUOLO_ADMIN_ASSOCIAZIONE])
                ->with('associazione:id,nome')
                ->orderBy('ruolo')->orderBy('email')
                ->get();

            if ($amministratori->isEmpty()) {
                $this->warn('Nessun amministratore trovato. Usa l\'installer o crea un utente.');

                return self::SUCCESS;
            }

            $this->table(['Email', 'Nome', 'Ruolo', 'Associazione', 'Attivo'], $amministratori->map(fn (Utente $u) => [
                $u->email,
                $u->nome_completo,
                $u->ruolo === Utente::RUOLO_SUPER_ADMIN ? 'Super admin' : 'Amministratore',
                $u->associazione_id !== null ? (string) $u->getRelation('associazione')?->nome : '—',
                $u->attivo ? 'sì' : 'no',
            ])->all());
            $this->line('Per generare un link: php artisan admin:recupera-accesso <email>');
            $this->line('Per azzerare la 2FA: php artisan admin:recupera-accesso <email> --azzera-2fa');
            $this->line('Per riattivare un super admin: php artisan admin:recupera-accesso <email> --riattiva');

            return self::SUCCESS;
        }

        $utente = Utente::query()->where('email', mb_strtolower(trim($email)))->first();
        if ($utente === null) {
            $this->error('Nessun utente con email '.$email.'.');

            return self::FAILURE;
        }

        if ($this->option('azzera-2fa')) {
            return $this->azzera2fa($utente);
        }

        if ($this->option('riattiva')) {
            return $this->riattiva($utente);
        }

        // createToken() è del broker concreto, non del contratto restituito dal facade
        /** @var PasswordBroker $broker */
        $broker = Password::broker('utenti');
        $token = $broker->createToken($utente);
        $url = route('password.reset', ['token' => $token, 'email' => $utente->email]);
        $minuti = (int) config('auth.passwords.utenti.expire', 60);

        $this->info('Link per reimpostare la password di '.$utente->email.' (valido '.$minuti.' minuti):');
        $this->line($url);
        if (SoloSso::attivo()) {
            $this->warn('Attenzione: è acceso «Solo SSO», quindi questo link non si apre. Per riaccendere le password: php artisan admin:recupera-accesso --disattiva-solo-sso');
        }
        if (! $utente->attivo) {
            $this->warn('Attenzione: l\'account è disattivato. Riattivalo prima, altrimenti l\'accesso resta bloccato.');
        }

        return self::SUCCESS;
    }

    private function disattivaSoloSso(): int
    {
        if (! SoloSso::attivo()) {
            $this->info('«Solo SSO» è già spento: si entra anche con la password.');

            return self::SUCCESS;
        }
        try {
            app(EnvEditor::class)->write(['AUTH_SOLO_SSO' => 'false']);
        } catch (Throwable $e) {
            $this->error('Il file .env non è stato modificato: '.$e->getMessage().' Scrivi a mano AUTH_SOLO_SSO=false e poi esegui php artisan config:clear.');

            return self::FAILURE;
        }
        Log::warning('admin:recupera-accesso: «Solo SSO» spento da riga di comando');
        activity('sicurezza')->log('Spento «Solo SSO» da riga di comando: la password apre di nuovo il pannello');
        $this->info('«Solo SSO» è spento: si entra di nuovo con la password.');
        $this->line('Chi non ne ha una la imposta con: php artisan admin:recupera-accesso <email>. Poi dovrà ricollegare l\'SSO dal profilo.');

        return self::SUCCESS;
    }

    /**
     * Solo super admin: un utente staff senza associazione non ha un contesto
     * in cui lavorare, va ricollegato dal pannello e lì riattivato.
     */
    private function riattiva(Utente $utente): int
    {
        if (! $utente->isSuperAdmin()) {
            $this->error('Si riattivano da qui solo i super admin. Gli altri utenti si ricollegano a un\'associazione e si riattivano dal pannello.');

            return self::FAILURE;
        }

        if ($utente->attivo) {
            $this->info('Il super admin '.$utente->email.' è già attivo.');

            return self::SUCCESS;
        }

        $utente->forceFill(['attivo' => true])->save();
        Log::warning('admin:recupera-accesso: super admin riattivato da riga di comando', ['utente_id' => $utente->id]);
        $this->info('Super admin '.$utente->email.' riattivato: può accedere e scegliere l\'associazione su cui lavorare.');

        return self::SUCCESS;
    }

    private function azzera2fa(Utente $utente): int
    {
        if ($utente->two_factor_secret === null && $utente->two_factor_confirmed_at === null) {
            $this->info('L\'utente '.$utente->email.' non ha la 2FA attiva: niente da azzerare.');

            return self::SUCCESS;
        }

        $utente->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        Log::warning('admin:recupera-accesso: 2FA azzerata da riga di comando', ['utente_id' => $utente->id]);

        $this->info('Autenticazione a due fattori azzerata per '.$utente->email.'.');
        if (EnsureSuperAdmin2fa::richiesta($utente) || app(ObbligoDoppioFattore::class)->bloccato($utente)) {
            $this->line('Al prossimo accesso dovrà riattivarla dalla pagina profilo prima di usare il gestionale.');
        }
        if (! $utente->attivo) {
            $this->warn('Attenzione: l\'account è disattivato. Riattivalo prima, altrimenti l\'accesso resta bloccato.');
        }

        return self::SUCCESS;
    }
}
