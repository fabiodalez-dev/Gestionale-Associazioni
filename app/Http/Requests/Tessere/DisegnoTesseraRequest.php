<?php

namespace App\Http\Requests\Tessere;

use App\Models\TesseraTemplate;
use App\Services\Tessere\Disegno\DisegnoTessera;
use App\Services\Tessere\FormatoStampaTessera;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Disegno inviato dall'editor, da salvare (PUT) o da vedere in PDF (POST).
 * Arriva come testo JSON: così i filtri sulle stringhe del modulo non ne
 * cambiano il contenuto, e DisegnoTessera lo controlla tutto insieme.
 *
 * @phpstan-import-type Disegno from DisegnoTessera
 */
class DisegnoTesseraRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->template()) === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $salva = $this->isMethod('PUT');

        return [
            'disegno' => ['required', 'string', 'max:'.DisegnoTessera::MAX_BYTE],
            'versione' => [Rule::requiredIf($salva), 'integer', 'min:0'],
            'attiva' => ['nullable', 'boolean'],
            'esempio' => [Rule::requiredIf(! $salva), 'string', Rule::in(['normale', 'lungo', 'minimo'])],
            'formato' => [Rule::requiredIf(! $salva), 'string', Rule::in([FormatoStampaTessera::CR80->value, FormatoStampaTessera::A4_10->value])],
        ];
    }

    public function template(): TesseraTemplate
    {
        /** @var TesseraTemplate $template */
        $template = $this->route('template');

        return $template;
    }

    /** @return Disegno */
    public function disegno(): array
    {
        $sfondi = $this->template()->getMedia(TesseraTemplate::COLLEZIONE_SFONDI)->pluck('file_name')->values()->all();

        return DisegnoTessera::valida(json_decode((string) $this->validated('disegno'), true, 16), $sfondi);
    }
}
