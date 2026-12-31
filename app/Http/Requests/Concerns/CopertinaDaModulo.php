<?php

namespace App\Http\Requests\Concerns;

use App\Rules\FotoSenzaPosizione;
use Illuminate\Support\Arr;

/**
 * Immagine di copertina nei moduli dell'evento e della serie: si carica un
 * file, un indirizzo di un altro sito non si accetta (#467).
 */
trait CopertinaDaModulo
{
    /** @return array<string, list<mixed>> */
    protected function regoleCopertina(): array
    {
        return [
            'copertina' => ['bail', 'nullable', 'image', 'mimes:jpeg,png,webp', 'max:5120', 'dimensions:max_width=7000,max_height=7000', new FotoSenzaPosizione],
            'togli_copertina' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, mixed> i dati dell'evento, senza l'immagine che si salva a parte */
    public function senzaCopertina(): array
    {
        return Arr::except($this->validated(), ['copertina', 'togli_copertina']);
    }
}
