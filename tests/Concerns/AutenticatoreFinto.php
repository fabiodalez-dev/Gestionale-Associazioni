<?php

namespace Tests\Concerns;

/**
 * Un telefono con le passkey, per le prove: crea le chiavi e firma come farebbe
 * il sensore di impronte (ES256, senza attestazione).
 */
final class AutenticatoreFinto
{
    public string $id;

    private \OpenSSLAsymmetricKey $chiave;

    private string $utente = '';

    private int $contatore = 0;

    public function __construct(private readonly string $origine)
    {
        $this->id = random_bytes(32);
        $this->chiave = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    /**
     * @param  array<string, mixed>  $opzioni
     * @return array<string, mixed>
     */
    public function crea(array $opzioni, ?string $origine = null): array
    {
        $this->utente = $opzioni['user']['id'];
        $punto = openssl_pkey_get_details($this->chiave)['ec'];
        // Chiave pubblica in COSE: curva P-256, algoritmo ES256
        $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20".str_pad($punto['x'], 32, "\0", STR_PAD_LEFT)."\x22\x58\x20".str_pad($punto['y'], 32, "\0", STR_PAD_LEFT);
        $dati = hash('sha256', $opzioni['rp']['id'], true)."\x45".pack('N', $this->contatore).str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$cose;
        $attestazione = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x59".pack('n', strlen($dati)).$dati;

        return $this->risposta(['clientDataJSON' => self::base64($this->cliente('webauthn.create', $opzioni, $origine)), 'attestationObject' => self::base64($attestazione)]);
    }

    /**
     * @param  array<string, mixed>  $opzioni
     * @param  bool  $verificato  falso se nessuno ha messo il dito o scritto il codice
     * @return array<string, mixed>
     */
    public function firma(array $opzioni, ?string $origine = null, bool $verificato = true, ?int $contatore = null): array
    {
        $this->contatore = $contatore ?? $this->contatore + 1;
        $dati = hash('sha256', $opzioni['rpId'], true).($verificato ? "\x05" : "\x01").pack('N', $this->contatore);
        $cliente = $this->cliente('webauthn.get', $opzioni, $origine);
        openssl_sign($dati.hash('sha256', $cliente, true), $firma, $this->chiave, OPENSSL_ALGO_SHA256);

        return $this->risposta(['clientDataJSON' => self::base64($cliente), 'authenticatorData' => self::base64($dati), 'signature' => self::base64($firma), 'userHandle' => $this->utente]);
    }

    /** @param  array<string, mixed>  $opzioni */
    private function cliente(string $tipo, array $opzioni, ?string $origine): string
    {
        return (string) json_encode(['type' => $tipo, 'challenge' => $opzioni['challenge'], 'origin' => $origine ?? $this->origine, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, string>  $risposta
     * @return array<string, mixed>
     */
    private function risposta(array $risposta): array
    {
        return ['id' => self::base64($this->id), 'rawId' => self::base64($this->id), 'type' => 'public-key', 'response' => $risposta];
    }

    private static function base64(string $byte): string
    {
        return rtrim(strtr(base64_encode($byte), '+/', '-_'), '=');
    }
}
