<?php

namespace Tests\Feature\Auth;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\Crypt;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/** Un file .env finto: né quello vero né le sue copie si toccano. */
trait EnvDiProva
{
    private TemporaryDirectory $cartellaEnv;

    private function preparaEnv(): void
    {
        $this->cartellaEnv = (new TemporaryDirectory)->deleteWhenDestroyed()->create();
        file_put_contents($this->cartellaEnv->path('prova.env'), "APP_NAME=Prova\n");
        config(['installer.env_file' => $this->cartellaEnv->path('prova.env'), 'installer.env_backups' => $this->cartellaEnv->path('copie')]);
    }

    /** Un segreto già salvato: cifrato nel file e restituito per la configurazione. */
    private function segretoNellEnv(string $chiave, string $segreto): string
    {
        $cifrato = Crypt::encryptString($segreto);
        file_put_contents($this->cartellaEnv->path('prova.env'), $chiave.'="'.$cifrato."\"\n", FILE_APPEND);

        return $cifrato;
    }

    /** @return array<string, string|null> */
    private function envScritto(): array
    {
        return Dotenv::parse((string) file_get_contents($this->cartellaEnv->path('prova.env')));
    }
}
