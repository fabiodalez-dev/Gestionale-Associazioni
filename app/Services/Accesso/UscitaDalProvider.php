<?php

namespace App\Services\Accesso;

use App\Models\SessioneStaff;
use App\Models\Utente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Il provider OpenID Connect avvisa che una persona è uscita (#322, OpenID
 * Connect Back-Channel Logout 1.0): le sue sessioni del pannello si chiudono
 * alla richiesta successiva, con qualsiasi driver di sessione.
 *
 * I token API personali restano: uscire dal browser non ferma un'integrazione.
 */
class UscitaDalProvider
{
    /** Un avviso vale al massimo sette minuti (ClienteOidc::uscita()): poi non serve più ricordarlo. */
    private const MINUTI_RICORDO = 15;

    public function __construct(private readonly AccessoOidc $oidc, private readonly SessioniOidcSoci $soci) {}

    /**
     * Un avviso non valido o un errore del database danno un'eccezione: il
     * provider non deve credere chiuso ciò che non lo è.
     *
     * @return int quante sessioni del pannello ha chiuso (quelle dei soci non hanno un elenco)
     */
    public function chiudi(string $token): int
    {
        $avviso = $this->oidc->uscita($token);
        $gia = 'oidc:uscita:'.hash('sha256', $avviso['iss'].'|'.$avviso['jti']);
        // Già eseguito: rifarlo chiuderebbe anche un accesso aperto nel frattempo
        if (! Cache::add($gia, true, now()->addMinutes(self::MINUTI_RICORDO))) {
            return 0;
        }

        try {
            $this->soci->chiudi($avviso['iss'], $avviso['sub'], $avviso['sid']);

            return DB::transaction(fn (): int => $this->esegui($avviso['iss'], $avviso['sub'], $avviso['sid']));
        } catch (Throwable $e) {
            // Il provider può riprovare con lo stesso avviso
            Cache::forget($gia);

            throw $e;
        }
    }

    private function esegui(string $issuer, ?string $sub, ?string $sid): int
    {
        if ($sid !== null) {
            $righe = SessioneStaff::query()->where('oidc_sid', $sid)->where('oidc_issuer', $issuer)->get()
                // Il database può ignorare gli spazi in fondo
                ->filter(fn (SessioneStaff $s): bool => hash_equals((string) $s->oidc_sid, $sid) && hash_equals((string) $s->oidc_issuer, $issuer));
            if ($righe->isNotEmpty()) {
                return $this->chiudiRighe(SessioneStaff::query()->whereKey($righe->modelKeys()), Utente::query()->find($righe->first()->utente_id));
            }
        }

        $utente = $sub === null ? null : $this->oidc->utente($sub);
        if ($utente === null) {
            return 0;
        }
        if ($sid !== null) {
            // Non sappiamo quale sessione sia: solo quelle aperte con il provider senza dirci il loro «sid»
            return $this->chiudiRighe(SessioneStaff::query()->di($utente)->where('oidc_issuer', $issuer)->whereNull('oidc_sid'), $utente);
        }

        // «Uscito da tutto»: anche i «Ricordami», che riaprirebbero la porta
        $utente->forceFill(['remember_token' => Str::random(60)])->save();
        $chiuse = $this->chiudiRighe(SessioneStaff::query()->di($utente), $utente);
        SessioneStaff::query()->di($utente)->where('ricordami', true)->update(['ricordami' => false]);

        return $chiuse;
    }

    /** @param  Builder<SessioneStaff>  $righe */
    private function chiudiRighe(Builder $righe, ?Utente $utente): int
    {
        $quante = $righe->aperte()->update(['chiusa_il' => now()]);
        if ($quante > 0 && $utente !== null) {
            activity('sicurezza')->performedOn($utente)->withProperties(['sessioni' => $quante])->log('Accesso chiuso da '.$this->oidc->nome());
        }

        return $quante;
    }
}
