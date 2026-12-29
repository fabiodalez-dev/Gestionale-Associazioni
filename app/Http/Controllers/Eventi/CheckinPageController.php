<?php

namespace App\Http\Controllers\Eventi;

use App\Http\Controllers\Controller;
use App\Support\Csp\CspNonce;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Pagina mobile standalone di check-in con scanner QR.
 *
 * Nessuna autenticazione di sessione: la pagina dialoga esclusivamente con
 * l'API REST /api/v1 tramite API key Bearer (permessi eventi:read ed eventi.checkin:write).
 *
 * Header di sicurezza dedicati (impostati qui e NON dal middleware globale
 * SecurityHeaders, escluso sulla rotta): la pagina richiede
 * Permissions-Policy: camera=(self) per lo scanner QR. Rispetto al legacy
 * la CSP è irrigidita: html5-qrcode è servita come asset locale, quindi
 * nessuna sorgente CDN esterna è ammessa; gli script inline della view
 * sono ammessi tramite nonce (CspNonce), non più con 'unsafe-inline'.
 */
class CheckinPageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $csp = "default-src 'self'; "
            ."style-src 'self' 'unsafe-inline'; "
            .'script-src '.CspNonce::scriptSrc().'; '
            ."img-src 'self' data: blob:; "
            ."media-src 'self' blob:; "
            ."connect-src 'self'; "
            ."font-src 'self';";

        // isSecure() tiene conto di X-Forwarded-Proto solo se il proxy è tra
        // quelli fidati (TrustProxies): l'header letto a mano era falsificabile.
        if ($request->isSecure()) {
            $csp = 'upgrade-insecure-requests; '.$csp;
        }

        return response()
            ->view('eventi.checkin', [
                'apiBaseUrl' => url('/api/v1'),
            ])
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->header('Permissions-Policy', 'camera=(self)')
            ->header('Content-Security-Policy', $csp);
    }
}
