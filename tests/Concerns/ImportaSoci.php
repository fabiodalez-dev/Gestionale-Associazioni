<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * L'import soci è a più passi (upload e mappatura delle colonne, anteprima,
 * poi conferma). Questo helper fa quello che farebbe l'utente accettando la
 * mappatura proposta, così i test che usano l'import come strumento non
 * dipendono dai singoli passi. Usa l'utente già autenticato nel test.
 */
trait ImportaSoci
{
    /**
     * Carica il file, accetta la mappatura proposta (eventualmente corretta
     * da $mappatura) e conferma. Ritorna la risposta della conferma.
     *
     * @param  array<int, string|null>  $mappatura  correzioni indice => campo
     */
    protected function importaSoci(UploadedFile $file, array $mappatura = []): TestResponse
    {
        $caricamento = $this->post(route('soci.import.store'), ['file' => $file]);

        if (! $caricamento->isOk()) {
            return $caricamento;
        }

        $caricamento->assertViewIs('soci.import-mappatura');

        $anteprima = $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => array_replace($caricamento->viewData('mappatura'), $mappatura),
        ]);

        if (! $anteprima->isOk()) {
            return $anteprima;
        }

        $anteprima->assertViewIs('soci.import-anteprima');

        return $this->post(route('soci.import.conferma'), [
            'token' => $anteprima->viewData('token'),
        ]);
    }
}
