<?php

namespace App\Rules;

use App\Support\Media\RiduciImmagine;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Riduce la foto e le toglie i dati nascosti (luogo dello scatto, telefono,
 * autore); se non ci riesce la rifiuta, invece di salvarla com'è. Va messa per
 * ultima, dopo «bail»: legge il file solo se il resto è a posto.
 */
class FotoSenzaPosizione implements ValidationRule
{
    /** @param  bool  $documento  accanto ad altri tipi di file, che passano come sono, e a scansioni molto grandi */
    public function __construct(private readonly bool $documento = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }
        if ($this->documento) {
            RiduciImmagine::applica($value);
        }
        if ($this->documento ? RiduciImmagine::conMetadati($value) : ! RiduciImmagine::ripulisci($value)) {
            $fail('Da questa foto non si riesce a togliere i dati nascosti, come il luogo dello scatto: salvala più piccola, come JPEG o PNG, e riprova.');
        }
    }
}
