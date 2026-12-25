<?php

namespace App\Services\Backup\FuoriServer;

use phpseclib4\Net\SFTP;
use RuntimeException;

/** SFTP con phpseclib 4: l'adattatore di Flysystem vuole ancora la 3, che non può stare insieme a quella già usata. */
class SpazioSftp implements SpazioEsterno
{
    public function __construct(private readonly SFTP $sftp, private readonly string $cartella) {}

    /** La chiave pubblica con cui il server si presenta, in base64. Non fa l'accesso. */
    public static function chiave(SFTP $sftp): string
    {
        // «ssh-ed25519 AAAA…»: il nome dell'algoritmo di firma può cambiare a parità di chiave
        return explode(' ', $sftp->getServerPublicHostKey() ?? '')[1] ?? throw new RuntimeException('Il server SFTP non ha dimostrato la sua identità.');
    }

    /** Controlla la chiave prima di mandare la password. */
    public function accedi(?string $chiaveConfermata, string $utente, string $password): self
    {
        if ($chiaveConfermata === null || ! hash_equals($chiaveConfermata, self::chiave($this->sftp))) {
            throw new RuntimeException('La chiave del server SFTP non è quella confermata. Prova di nuovo il collegamento e confronta l\'impronta con quella del fornitore.');
        }
        if (! $this->sftp->login($utente, $password)) {
            throw new RuntimeException('Utente o password non accettati.');
        }

        return $this;
    }

    public function scrivi(string $nome, $flusso): void
    {
        $this->sftp->mkdir($this->cartella, -1, true);
        $this->sftp->put($this->cartella.'/'.$nome, $flusso);
    }

    public function elenco(): array
    {
        $file = [];
        foreach ($this->sftp->rawlist($this->cartella) as $nome => $voce) {
            $voce = (array) $voce;
            if (! in_array($nome, ['.', '..'], true)) {
                $file[(string) $nome] = (int) ($voce['size'] ?? 0);
            }
        }

        return $file;
    }

    public function elimina(string $nome): void
    {
        $this->sftp->delete($this->cartella.'/'.$nome, false);
    }
}
