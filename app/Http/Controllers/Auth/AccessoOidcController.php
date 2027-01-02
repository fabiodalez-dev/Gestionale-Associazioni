<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\AreaSoci\OidcController;
use App\Services\Accesso\AccessoEsterno;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SessioniStaff;
use App\Services\Accesso\SoloSso;
use App\Services\Accesso\UscitaDalProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Accesso con il provider OpenID Connect dell'organizzazione (#304). */
class AccessoOidcController extends AccessoEsternoController
{
    public function __construct(private readonly AccessoOidc $oidc, SenzaPassword $senzaPassword, SoloSso $soloSso, SessioniStaff $sessioni)
    {
        parent::__construct($oidc, $senzaPassword, $soloSso, $sessioni);
    }

    /** Il provider conosce un solo indirizzo di ritorno: chi è partito dall'area soci (#500) prosegue là. */
    public function completa(Request $request): RedirectResponse
    {
        // Due schede aperte dall'area soci: la seconda a tornare non trova più la richiesta, ma il socio è già entrato
        if (! $this->oidc->inCorso($request) && Auth::guard('socio')->check() && ! Auth::guard('web')->check()) {
            return redirect()->route('area-soci.dashboard');
        }

        return AccessoEsterno::deiSoci($this->oidc->azioneInCorso($request))
            ? app(OidcController::class)->completa($request, $this->oidc)
            : parent::completa($request);
    }

    /**
     * Il provider avvisa che una persona è uscita (#322). Arriva dal suo server,
     * senza sessione né cookie: vale solo la firma del token.
     */
    public function uscita(Request $request, AccessoOidc $oidc, UscitaDalProvider $uscita): Response
    {
        abort_unless($oidc->attivo(), 404);
        $token = $request->post('logout_token');
        $stato = 200;
        try {
            if (! is_string($token) || strlen($token) > 16384) {
                throw new RuntimeException('Manca il «logout_token».');
            }
            $uscita->chiudi($token);
        } catch (Throwable $e) {
            // Il motivo serve a chi configura il provider; il token non si scrive
            Log::warning('Avviso di uscita dal provider non eseguito', ['errore' => $e->getMessage()]);
            $stato = 400;
        }

        return response('', $stato, ['Cache-Control' => 'no-store']);
    }
}
