<?php

namespace App\Services\Accesso;

use App\Models\Socio;
use App\Support\LegameSessione;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Chiude le aree soci aperte con il provider quando il provider avvisa che la
 * persona è uscita (#500). I soci non hanno un elenco delle sessioni, come lo
 * staff: la sessione ricorda da quale accesso è nata, e l'avviso resta in cache
 * finché può esserci una sessione aperta prima.
 *
 * Gli accessi con la password non si toccano.
 */
class SessioniOidcSoci
{
    private const SESSIONE = 'area_soci.oidc';

    /**
     * L'accesso appena fatto, da ricordare con segna().
     *
     * @param  array{sub: string, sessione: array{issuer: string, sid: ?string}|null}  $identita
     * @return array{issuer: string, sub: string, sid: ?string, inizio: int}
     */
    public static function accesso(array $identita): array
    {
        return [
            'issuer' => $identita['sessione']['issuer'] ?? '',
            'sub' => $identita['sub'],
            'sid' => $identita['sessione']['sid'] ?? null,
            'inizio' => now()->getTimestampMs(),
        ];
    }

    /** @param  array<array-key, mixed>  $accesso */
    public static function segna(Request $request, array $accesso): void
    {
        $request->session()->put(self::SESSIONE, $accesso);
    }

    public static function dimentica(Request $request): void
    {
        $request->session()->forget(self::SESSIONE);
    }

    /** Vero se la sessione è nata da un accesso con il provider che non vale più. */
    public static function chiusa(Request $request): bool
    {
        $accesso = $request->session()->get(self::SESSIONE);
        if (! is_array($accesso) || ! is_string($accesso['issuer'] ?? null) || ! is_string($accesso['sub'] ?? null)) {
            return false;
        }
        // Scollegato nel frattempo, magari da un operatore perché lo usava qualcun altro
        $socio = auth('socio')->user();
        if ($socio instanceof Socio && [$socio->oidc_issuer, $socio->oidc_sub] !== [$accesso['issuer'], $accesso['sub']]) {
            return true;
        }
        $sid = $accesso['sid'] ?? null;
        $chiavi = [
            self::chiave('tutte', $accesso['issuer'], $accesso['sub']),
            is_string($sid) ? self::chiave('sid', $accesso['issuer'], $sid) : self::chiave('senza-sid', $accesso['issuer'], $accesso['sub']),
        ];

        // Un accesso fatto dopo l'avviso vale
        return array_any(Cache::many($chiavi), fn (mixed $uscita): bool => is_numeric($uscita) && (int) $uscita >= (int) ($accesso['inizio'] ?? 0));
    }

    /**
     * A ogni richiesta, in qualunque pagina: chi resta sul sito pubblico tiene viva la sessione più a lungo
     * dell'avviso, e poi ritroverebbe l'area soci aperta.
     */
    public static function controlla(Request $request): void
    {
        if ($request->hasSession() && self::chiusa($request) && auth('socio')->check()) {
            LegameSessione::chiudi($request, 'socio');
            self::dimentica($request);
        }
    }

    /** Con il «sid» si chiude quella sessione, e quelle di cui il provider non ce l'ha detto; senza, tutte. */
    public function chiudi(string $issuer, ?string $sub, ?string $sid): void
    {
        if ($sid !== null) {
            $this->ricorda(self::chiave('sid', $issuer, $sid));
        }
        if ($sub !== null) {
            $this->ricorda(self::chiave($sid === null ? 'tutte' : 'senza-sid', $issuer, $sub));
        }
    }

    private function ricorda(string $chiave): void
    {
        if (! Cache::put($chiave, now()->getTimestampMs(), now()->addMinutes((int) config('session.lifetime') + 5))) {
            throw new RuntimeException('L\'uscita dei soci non si è potuta registrare.');
        }
    }

    private static function chiave(string $tipo, string $issuer, string $valore): string
    {
        return 'oidc:soci:'.$tipo.':'.hash('sha256', $issuer.'|'.$valore);
    }
}
