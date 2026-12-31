<?php

namespace App\Services\Eventi;

use App\Models\Evento;
use App\Support\Media\NomeFileSicuro;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Immagine di copertina dell'evento, caricata nel gestionale (disco public).
 * Ogni data di una serie ha la sua copia: eliminarne una non toglie
 * l'immagine alle altre.
 */
class CopertinaEvento
{
    /**
     * Ciò che chiede il modulo dell'evento: un'immagine nuova, o toglierla.
     *
     * @param  iterable<Evento>  $eventi
     */
    public function daModulo(FormRequest $richiesta, iterable $eventi): void
    {
        $file = $richiesta->file('copertina');
        foreach ($eventi as $evento) {
            if ($file instanceof UploadedFile) {
                $this->salva($evento, $file);
            } elseif ($richiesta->boolean('togli_copertina')) {
                $evento->clearMediaCollection(Evento::COLLEZIONE_COPERTINA);
                $evento->update(['immagine_url' => null]);
            }
        }
    }

    /** Il file è già ridotto e senza dati nascosti (FotoSenzaPosizione, nella richiesta). */
    private function salva(Evento $evento, UploadedFile $file): void
    {
        $media = $evento->addMedia($file)->preservingOriginal()
            ->usingName('copertina')
            ->usingFileName(NomeFileSicuro::per($file, 'evento-', NomeFileSicuro::IMMAGINI, 'jpg'))
            ->toMediaCollection(Evento::COLLEZIONE_COPERTINA);
        // La colonna cambia con l'immagine: i siti collegati ricevono l'aggiornamento
        $evento->update(['immagine_url' => $media->getFullUrl()]);
    }
}
