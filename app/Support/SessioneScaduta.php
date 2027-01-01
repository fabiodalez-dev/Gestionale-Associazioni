<?php

namespace App\Support;

use App\Http\Middleware\AreaSoci\AutenticaSocio;
use App\Http\Middleware\FrontendPubblico\AutenticaAccount;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Quando la sessione finisce con una pagina ancora aperta (#475): chi era
 * collegato torna al suo login, chi compilava un modulo pubblico torna al
 * modulo con quello che aveva scritto, tutti e due con una spiegazione. E la
 * pagina lasciata aperta avvisa prima della scadenza, poi si chiude da sola
 * (partials/sessione-inattiva).
 */
final class SessioneScaduta
{
    /** Messaggi da mostrare alla pagina dopo (partials/sessione-scaduta). */
    public const ACCESSO = 'sessione_scaduta';

    public const PAGINA = 'pagina_vecchia';

    /** Campi che non si ripropongono mai dopo un errore, oltre alle password. */
    public const MAI_RIPROPOSTI = [
        'firma_png', 'segreto', 'bot_token', 'token', 'conferma_password',
        // Chiavi dei pagamenti, della posta e dei wallet dell'associazione
        'stripe_secret_key', 'stripe_webhook_secret', 'paypal_client_secret', 'smtp_pass', 'apple_password', 'credenziali_json',
        // Impostazioni di sistema: se la conferma dell'identità non riesce i segreti scritti non restano nella sessione
        'DB_PASSWORD', 'MAIL_PASSWORD', 'GOOGLE_LOGIN_CLIENT_SECRET', 'OIDC_LOGIN_CLIENT_SECRET', 'BACKUP_ARCHIVE_PASSWORD', 'UPDATE_GITHUB_TOKEN',
    ];

    /** Nel dubbio non si ripropone: qui arriva qualunque modulo del sito, anche quelli dei plugin. */
    private const SEMBRA_SEGRETO = '/^_|pass(word|key|$)|secret|segret[oi]|token|credenzial|(^|_)(key|chiave)$|^firma/i';

    /**
     * Il modulo ha un gettone che non vale più. Null: resta l'errore 419, che
     * serve agli script e a chi arriva da un altro sito.
     */
    public static function risposta(Request $request): ?RedirectResponse
    {
        if (! $request->hasSession() || ! self::daUnaPagina($request)) {
            return null;
        }

        $pagina = self::paginaPrecedente($request);
        $guardia = self::guardia($request);
        if ($guardia !== null && ! Auth::guard($guardia)->check()) {
            if ($pagina !== null) {
                $request->session()->put('url.intended', $pagina);
            }
            self::segna($request);

            return redirect()->to(self::login($request, $guardia));
        }

        return $pagina === null ? null : redirect()->to($pagina)
            ->withInput(self::riproponibili($request->input()))
            ->with(self::PAGINA, true);
    }

    /**
     * Anche quando il modulo passa il controllo ma l'accesso non c'è più: i
     * browser di oggi dicono da soli che la richiesta parte da questo sito, e
     * l'errore 419 non arriva. Aprire una pagina senza accesso è normale.
     */
    public static function segna(Request $request): void
    {
        if ($request->hasSession() && ! $request->isMethodSafe() && self::daUnaPagina($request)) {
            $request->session()->flash(self::ACCESSO, true);
        }
    }

    /**
     * Per la pagina che si sta mostrando: dopo quanti minuti senza contatti
     * scade e dove si rientra. Null se non chiede l'accesso o se la persona ha
     * scelto «Ricordami», che la farebbe rientrare da sola.
     *
     * @return array{guardia: string, minuti: int, login: string}|null
     *
     * @api usata da partials/sessione-inattiva
     */
    public static function perLaPagina(Request $request): ?array
    {
        $guardia = self::guardia($request);
        $accesso = $guardia === null ? null : Auth::guard($guardia);
        if ($guardia === null || ! $accesso instanceof SessionGuard || ! $accesso->check() || $request->cookies->has($accesso->getRecallerName())) {
            return null;
        }

        return ['guardia' => $guardia, 'minuti' => max(1, (int) config('session.lifetime')), 'login' => self::login($request, $guardia)];
    }

    /**
     * @param  array<array-key, mixed>  $dati
     * @return array<array-key, mixed>
     */
    private static function riproponibili(array $dati): array
    {
        $tenuti = [];
        foreach ($dati as $campo => $valore) {
            if (is_string($campo) && (in_array($campo, self::MAI_RIPROPOSTI, true) || preg_match(self::SEMBRA_SEGRETO, $campo) === 1)) {
                continue;
            }
            $tenuti[$campo] = is_array($valore) ? self::riproponibili($valore) : $valore;
        }

        return $tenuti;
    }

    /** L'accesso chiesto dalla rotta: web, socio, account o nessuno. */
    private static function guardia(Request $request): ?string
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            $nome = is_string($middleware) ? explode(':', $middleware)[0] : '';
            $guardia = match ($nome) {
                'auth', Authenticate::class => 'web',
                AutenticaSocio::class => 'socio',
                AutenticaAccount::class => 'account',
                default => null,
            };
            if ($guardia !== null) {
                return $guardia;
            }
        }

        return null;
    }

    private static function login(Request $request, string $guardia): string
    {
        $slug = $guardia === 'account' ? AutenticaAccount::slugTenantCorrente($request) : null;

        return match (true) {
            $slug !== null => route('pubblico.login', $slug),
            $guardia === 'socio' => route('area-soci.login'),
            default => route('login'),
        };
    }

    /** Un modulo inviato da una pagina, non uno script né un altro sito. */
    private static function daUnaPagina(Request $request): bool
    {
        return ! $request->expectsJson() && ! $request->ajax()
            && $request->header('Sec-Fetch-Site') !== 'cross-site'
            && in_array($request->header('Sec-Fetch-Mode', 'navigate'), ['navigate', ''], true);
    }

    private static function paginaPrecedente(Request $request): ?string
    {
        $pagina = url()->previous('');

        return str_starts_with($pagina, $request->getSchemeAndHttpHost().'/') ? $pagina : null;
    }
}
