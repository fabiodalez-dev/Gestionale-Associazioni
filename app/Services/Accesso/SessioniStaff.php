<?php

namespace App\Services\Accesso;

use App\Models\Accesso;
use App\Models\SessioneStaff;
use App\Models\Utente;
use App\Notifications\Auth\NuovoDispositivoNotification;
use App\Support\Dispositivo;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Dove è entrata una persona dello staff: elenco, chiusura a distanza e avviso
 * per i dispositivi mai visti.
 *
 * Il browser si riconosce da un cookie suo; nella sessione c'è l'id della riga,
 * ricontrollato a ogni richiesta (EnsureUtenteAttivo). Una riga chiusa non si
 * riapre: chi rientra ne ha una nuova, così la vecchia sessione resta morta.
 *
 * Vale per ogni via di accesso, perché parte dall'evento di login. Se la
 * tabella non c'è ancora (aggiornamento a metà) nessuno resta chiuso fuori.
 */
class SessioniStaff
{
    public const COOKIE = 'dispositivo_staff';

    /** Dopo questi mesi senza usarlo un dispositivo torna «mai visto». */
    public const MESI = 12;

    /** Chiave nella sessione di Laravel: «id utente|id riga». */
    public const SESSIONE = 'sessione_staff';

    /** Chiave nella sessione: la sessione del provider OpenID Connect, finché non c'è la riga (con la 2FA nasce dopo). */
    private const REMOTA = 'sessione_provider';

    /** Giorni in cui i dispositivi usati prima dell'aggiornamento si riconoscono dal registro degli accessi. */
    private const GIORNI_PASSAGGIO = 30;

    private const MINUTI_AGGIORNAMENTO_USO = 5;

    /** A ogni login. Con $avvisa un dispositivo mai visto manda un'email alla persona. */
    public function apri(Request $request, Utente $utente, bool $ricordami, bool $avvisa = true): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $this->seCiSonoLeTabelle(function () use ($request, $utente, $ricordami, $avvisa): void {
            $cookie = $request->cookie(self::COOKIE);
            $token = is_string($cookie) && strlen($cookie) === 64 ? $cookie : Str::random(64);
            Cookie::queue(self::COOKIE, $token, self::MESI * 31 * 1440);

            $dispositivo = hash('sha256', $token);
            $descrizione = Dispositivo::descrizione($request->userAgent());
            $nuovo = $avvisa && $this->maiVisto($utente, $dispositivo, $descrizione);

            $sessione = SessioneStaff::query()->di($utente)->aperte()->where('dispositivo', $dispositivo)->first()
                ?? new SessioneStaff(['utente_id' => $utente->id, 'dispositivo' => $dispositivo]);
            $sessione->fill(['descrizione' => $descrizione, 'ip' => $request->ip(), 'ricordami' => $ricordami, 'ultimo_uso_at' => now(), ...$this->remota($request, $utente)])->save();
            $request->session()->put(self::SESSIONE, $utente->id.'|'.$sessione->id);

            // Un doppio invio del modulo di accesso arriva senza cookie: una sola email
            if ($nuovo && Cache::add('nuovo-dispositivo:'.$utente->id.':'.sha1($descrizione.$request->ip()), true, now()->addMinutes(10))) {
                $utente->notify(new NuovoDispositivoNotification($descrizione, (string) $request->ip(), now()->timezone('Europe/Rome')->format('d/m/Y \\a\\l\\l\\e H:i')));
            }
        });
    }

    /**
     * Chi è appena tornato da un servizio esterno: al login la riga saprà con
     * quale sessione del provider è nata; se è già dentro si aggiorna adesso.
     *
     * @param  array{issuer: string, sid: ?string}|null  $sessione  null se il servizio non avvisa delle uscite
     */
    public function daProvider(Request $request, Utente $utente, ?array $sessione): void
    {
        $request->session()->put(self::REMOTA, $sessione === null ? null : ['utente' => $utente->id] + $sessione);
        $corrente = $sessione === null ? null : $this->corrente($request, $utente);
        if ($corrente !== null) {
            $this->seCiSonoLeTabelle(fn () => SessioneStaff::query()->di($utente)->aperte()->whereKey($corrente)->update($this->remota($request, $utente)));
        }
    }

    /** Chi entra con la password lascia perdere un accesso con il provider rimasto a metà. */
    public function senzaProvider(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::REMOTA);
        }
    }

    /** False se la sessione è stata chiusa da un altro dispositivo o dal provider. */
    public function valida(Request $request, Utente $utente): bool
    {
        if (! $request->hasSession()) {
            return true;
        }

        return $this->seCiSonoLeTabelle(function () use ($request, $utente): bool {
            $id = $this->corrente($request, $utente);
            if ($id === null) {
                // Aperta prima dell'aggiornamento: entra nell'elenco senza avvisi.
                // Più richieste insieme ne scrivono una sola
                if (Cache::add('sessione-staff:'.$utente->id.':'.$request->session()->getId(), true, 10)) {
                    $this->apri($request, $utente, $request->cookies->has(Auth::guard('web')->getRecallerName()), avvisa: false);
                }

                return true;
            }

            $sessione = SessioneStaff::query()->di($utente)->aperte()->find($id);
            if ($sessione?->ultimo_uso_at->lt(now()->subMinutes(self::MINUTI_AGGIORNAMENTO_USO))) {
                $sessione->update(['ultimo_uso_at' => now(), 'ip' => $request->ip()]);
            }

            return $sessione !== null;
        }) ?? true;
    }

    /**
     * Dispositivi da cui si può ancora entrare senza password, quello in uso per primo.
     *
     * @return Collection<int, SessioneStaff>
     */
    public function elenco(Request $request, Utente $utente): Collection
    {
        $corrente = $this->corrente($request, $utente);

        return SessioneStaff::query()->di($utente)->aperte()
            ->where(fn (Builder $q) => $q->where('id', $corrente)
                ->orWhere('ultimo_uso_at', '>', now()->subMinutes((int) config('session.lifetime')))
                ->orWhere(fn (Builder $r) => $r->where('ricordami', true)->where('ultimo_uso_at', '>', now()->subMinutes((int) config('auth.guards.web.remember')))))
            ->orderByDesc('ultimo_uso_at')->get()
            ->sortByDesc(fn (SessioneStaff $s): bool => $s->id === $corrente)
            ->unique('dispositivo')->values();
    }

    /** Chiude un altro dispositivo, o tutti gli altri. Restituisce quanti ne ha chiusi. */
    public function chiudiAltri(Request $request, Utente $utente, ?SessioneStaff $sessione = null): int
    {
        $questo = SessioneStaff::query()->di($utente)->find($this->corrente($request, $utente))?->dispositivo;
        $dispositivi = SessioneStaff::query()->di($utente)->aperte()->where('dispositivo', '!=', (string) $questo)
            ->when($sessione, fn (Builder $q) => $q->where('dispositivo', $sessione?->dispositivo))
            ->distinct()->pluck('dispositivo');
        $quanti = $dispositivi->count();
        if ($quanti === 0) {
            return 0;
        }

        SessioneStaff::query()->di($utente)->aperte()->whereIn('dispositivo', $dispositivi)->update(['chiusa_il' => now()]);
        // Da qui in poi è di nuovo «mai visto»: se qualcuno rientra da lì arriva l'email
        SessioneStaff::query()->di($utente)->whereIn('dispositivo', $dispositivi)->update(['dispositivo' => '']);
        // Il cookie «Ricordami» è uno per persona: cambiandolo non riapre più nessun dispositivo
        $utente->forceFill(['remember_token' => Str::random(60)])->save();
        $this->senzaRicordami($utente);
        activity('sicurezza')->causedBy($utente)->performedOn($utente)->log($quanti === 1 ? 'Chiuso l\'accesso da un altro dispositivo' : "Chiuso l'accesso da {$quanti} altri dispositivi");

        return $quanti;
    }

    /** All'uscita: una copia della sessione non serve più a niente. */
    public function esci(Request $request, Utente $utente): void
    {
        $this->seCiSonoLeTabelle(function () use ($request, $utente): void {
            SessioneStaff::query()->di($utente)->aperte()->whereKey((string) $this->corrente($request, $utente))->update(['chiusa_il' => now()]);
            // Laravel cambia il cookie «Ricordami» di tutti a ogni uscita
            $this->senzaRicordami($utente);
        });
        // Se la persona rientra nella stessa sessione, la riga appena chiusa non la rimanda fuori
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSIONE);
        }
    }

    /** Password cambiata o utente disattivato: resta aperta solo la sessione di chi lo sta facendo per sé. */
    public function chiudiDopoRevoca(Request $request, Utente $utente): void
    {
        $this->seCiSonoLeTabelle(function () use ($request, $utente): void {
            $corrente = $utente->attivo && Auth::guard('web')->id() === $utente->id ? $this->corrente($request, $utente) : null;
            SessioneStaff::query()->di($utente)->aperte()->where('id', '!=', (string) $corrente)->update(['chiusa_il' => now()]);
            $this->senzaRicordami($utente);
        });
    }

    public function corrente(Request $request, Utente $utente): ?string
    {
        $salvata = $request->hasSession() ? $request->session()->get(self::SESSIONE) : null;

        return is_string($salvata) && str_starts_with($salvata, $utente->id.'|') ? Str::after($salvata, '|') : null;
    }

    /** @return array{oidc_issuer: ?string, oidc_sid: ?string} */
    private function remota(Request $request, Utente $utente): array
    {
        $remota = $request->session()->pull(self::REMOTA);
        $sua = is_array($remota) && $remota['utente'] === $utente->id;

        return ['oidc_issuer' => $sua ? $remota['issuer'] : null, 'oidc_sid' => $sua ? $remota['sid'] : null];
    }

    private function senzaRicordami(Utente $utente): void
    {
        SessioneStaff::query()->di($utente)->where('ricordami', true)->update(['ricordami' => false]);
    }

    private function maiVisto(Utente $utente, string $dispositivo, string $descrizione): bool
    {
        $note = SessioneStaff::query()->di($utente);
        if ((clone $note)->where('dispositivo', $dispositivo)->exists()) {
            return false;
        }

        // Chiuso a distanza: se si rientra da lì l'email arriva, anche durante il passaggio
        if ((clone $note)->where('dispositivo', '')->where('descrizione', $descrizione)->exists()) {
            return true;
        }

        $prima = $note->min('created_at');
        $prima = $prima === null ? null : Carbon::parse($prima);
        $accessi = Accesso::allTenants()->where('guard', 'web')->where('esito', Accesso::ESITO_LOGIN)
            ->where('autenticabile_type', $utente->getMorphClass())->where('autenticabile_id', $utente->id)
            ->when($prima, fn (Builder $q) => $q->where('created_at', '<', $prima));

        // Non dal registro degli accessi, che dopo 12 mesi si svuota
        if ($prima === null && ($utente->primoAccesso ?? $utente->last_login === null)) {
            return false; // primo accesso in assoluto
        }

        // Dopo l'aggiornamento nessun browser ha ancora il cookie: quelli già
        // usati si riconoscono dal registro, o l'email arriverebbe a tutti
        if ($prima === null || $prima->gt(now()->subDays(self::GIORNI_PASSAGGIO))) {
            return $accessi->where('created_at', '>=', now()->subMonths(self::MESI))->distinct()->pluck('user_agent')
                ->doesntContain(fn (?string $agente): bool => Dispositivo::descrizione($agente) === $descrizione);
        }

        return true;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $azione
     * @return T|null
     */
    private function seCiSonoLeTabelle(Closure $azione): mixed
    {
        try {
            return $azione();
        } catch (QueryException $e) {
            Log::warning('Dispositivi dello staff non aggiornati', ['errore' => $e->getMessage()]);

            return null;
        }
    }
}
