<?php

namespace App\Services\Accesso;

use App\Http\Requests\AreaSoci\LoginSocioRequest;
use App\Mail\LinkAccessoMail;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\LinkAccesso;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use App\Settings\AccessoSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Accesso con un link via email: vale pochi minuti e una volta sola, solo
 * nelle associazioni che lo attivano e solo per chi potrebbe già entrare con
 * la password. Un link nuovo non annulla i precedenti (nessuno può chiudere
 * fuori un altro chiedendone di continuo); usarne uno li annulla tutti.
 */
class AccessoConLink
{
    public const MINUTI = 15;

    /**
     * Minuti tra un'email e l'altra alla stessa persona. Meno di MINUTI: chi
     * ne chiede di continuo al posto suo non le toglie mai un link valido.
     */
    private const PAUSA = 10;

    public function mandaASoci(string $email): void
    {
        Socio::allTenants()->with('associazione')->where('email', $email)
            ->whereIn('stato', Socio::STATI_CON_ACCESSO_AREA_SOCI)
            ->whereNotNull('password_hash')
            ->orderBy('id')->limit(LoginSocioRequest::MAX_CANDIDATI)->get()
            ->each(fn (Socio $socio) => $this->manda('socio', $socio));
    }

    public function mandaAdAccount(Associazione $associazione, string $email): void
    {
        $account = Account::query()->withoutGlobalScope('associazione')->with('associazione')
            ->where('associazione_id', $associazione->id)->where('email', $email)->first();
        if ($account !== null) {
            $this->manda('account', $account);
        }
    }

    /** Vero se almeno un'associazione lo usa: l'area soci ha un accesso unico per tutte. */
    public static function attivoDaQualcheParte(): bool
    {
        return DB::table('settings')->whereNotNull('associazione_id')->where('group', AccessoSettings::group())->where('name', 'link_email')
            ->pluck('payload')->contains(fn ($valore) => json_decode((string) $valore) === true);
    }

    public static function attivo(?Associazione $associazione): bool
    {
        return $associazione?->impostazioni(AccessoSettings::class)->link_email ?? false;
    }

    /** Il link e la persona, se è ancora buono. */
    public function trova(string $guard, string $token, ?string $associazioneId = null): ?LinkAccesso
    {
        $link = LinkAccesso::query()->withoutGlobalScopes()->with('associazione')
            ->where('token_hash', hash('sha256', $token))->where('guard', $guard)
            ->when($associazioneId !== null, fn ($q) => $q->where('associazione_id', $associazioneId))
            ->whereNull('usato_il')->where('scade_il', '>', now())->first();
        $persona = $link === null ? null : $this->persona($link);

        return $persona !== null && self::attivo($link->associazione) && hash_equals($link->impronta, $this->impronta($persona)) ? $link : null;
    }

    public function persona(LinkAccesso $link): Socio|Account|null
    {
        $persona = $link->guard === 'socio'
            ? Socio::allTenants()->find($link->persona_id)
            : Account::query()->withoutGlobalScope('associazione')->find($link->persona_id);

        return $persona !== null && $this->puoEntrare($persona) ? $persona : null;
    }

    /** Consuma il link e apre la sessione; null se non vale più. */
    public function entra(string $guard, string $token, ?string $associazioneId = null): Socio|Account|null
    {
        $persona = DB::transaction(function () use ($guard, $token, $associazioneId): Socio|Account|null {
            $link = $this->trova($guard, $token, $associazioneId);
            // L'aggiornamento condizionato fa vincere una sola richiesta
            if ($link === null || LinkAccesso::query()->withoutGlobalScopes()->whereKey($link->id)->whereNull('usato_il')->update(['usato_il' => now()]) !== 1) {
                return null;
            }
            LinkAccesso::query()->withoutGlobalScopes()->where('guard', $guard)->where('persona_id', $link->persona_id)->whereNull('usato_il')->update(['usato_il' => now()]);

            return $this->persona($link);
        });

        if ($persona !== null) {
            Auth::guard($guard)->login($persona);
            RateLimiter::clear($this->chiave($guard, $persona));
        }

        return $persona;
    }

    private function manda(string $guard, Socio|Account $persona): void
    {
        $associazione = $persona->associazione;
        if ($associazione === null || ! self::attivo($associazione) || ! $this->puoEntrare($persona)) {
            return;
        }
        if (! RateLimiter::attempt($this->chiave($guard, $persona), 1, fn () => true, self::PAUSA * 60)) {
            return;
        }

        LinkAccesso::query()->withoutGlobalScopes()->where('scade_il', '<', now()->subDay())->delete();
        $token = bin2hex(random_bytes(32));
        LinkAccesso::query()->create([
            'associazione_id' => $associazione->id,
            'guard' => $guard,
            'persona_id' => $persona->id,
            'token_hash' => hash('sha256', $token),
            'impronta' => $this->impronta($persona),
            'scade_il' => now()->addMinutes(self::MINUTI),
        ]);

        $url = $guard === 'socio'
            ? route('area-soci.accesso-link.mostra', ['token' => $token])
            : route('pubblico.accesso-link.mostra', ['associazione' => $associazione->slug, 'token' => $token]);
        try {
            $mail = new LinkAccessoMail($persona, $url);
            // Con l'SMTP dell'associazione, come le altre email che la riguardano
            $mailer = TenantNotificationMailer::mailer($associazione);
            if ($mailer !== null) {
                $mail->from($associazione->smtpSetting->from_email, $associazione->smtpSetting->from_name ?: $associazione->nome);
            }
            Mail::mailer($mailer)->to($persona->email)->send($mail);
        } catch (Throwable $e) {
            report($e);
            // Non è arrivato niente: chi riprova non deve aspettare la pausa
            RateLimiter::clear($this->chiave($guard, $persona));
        }
    }

    /**
     * Un account con l'email mai verificata potrebbe averlo creato qualcun
     * altro con quell'indirizzo: niente link finché non è verificata.
     */
    private function puoEntrare(Socio|Account $persona): bool
    {
        return $persona instanceof Socio
            ? $persona->puoAccedereAreaSoci()
            : ! $persona->trashed() && $persona->attivo && $persona->email_verified_at !== null;
    }

    private function chiave(string $guard, Socio|Account $persona): string
    {
        return 'link-accesso:'.$guard.':'.$persona->id;
    }

    private function impronta(Socio|Account $persona): string
    {
        return hash('sha256', $persona->getAuthPassword().'|'.$persona->email);
    }
}
