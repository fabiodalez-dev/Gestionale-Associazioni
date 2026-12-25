<?php

namespace App\Services\Accesso;

use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use Laravel\Socialite\Two\GoogleProvider;
use RuntimeException;

/**
 * Dialogo con Google (OpenID Connect, codice con PKCE) tramite Socialite.
 * L'unica classe che esce verso il servizio: nelle prove si sostituisce.
 */
class ClienteGoogle
{
    /** Pagina di Google a cui mandare la persona. */
    public function indirizzo(string $clientId, string $segreto, string $stato, string $nonce, string $dominio): string
    {
        return $this->provider($clientId, $segreto)
            ->with([
                'state' => $stato,
                'nonce' => $nonce,
                // Solo per comodità di chi accede: il dominio si ricontrolla nel token
                'hd' => $dominio,
                'prompt' => 'select_account',
            ])
            ->redirect()
            ->getTargetUrl();
    }

    /**
     * Scambia il codice e legge l'ID token. Si usa il token e non «userinfo»
     * (la strada predefinita di Socialite) perché solo lì Google garantisce
     * il dominio e il nonce. Socialite ne controlla firma, emittente,
     * destinatario e scadenza.
     *
     * @return array<string, mixed>
     */
    public function dichiarazioni(string $clientId, string $segreto, string $codice): array
    {
        $provider = $this->provider($clientId, $segreto);
        $token = $provider->getAccessTokenResponse($codice)['id_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Google non ha restituito l\'ID token.');
        }

        // Sui server condivisi l'orologio può essere indietro di qualche secondo
        JWT::$leeway = max(JWT::$leeway, 60);

        return $provider->userFromToken($token)->getRaw();
    }

    private function provider(string $clientId, string $segreto): GoogleProvider
    {
        $provider = new GoogleProvider(request(), $clientId, $segreto, route('google.ritorno'));

        // Lo state lo crea e lo controlla AccessoGoogle, con il nonce e la scadenza
        return $provider->stateless()->enablePKCE()
            ->setHttpClient(app(Client::class, ['config' => ['timeout' => 10]]));
    }
}
