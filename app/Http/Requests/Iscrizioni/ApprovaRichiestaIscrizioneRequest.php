<?php

namespace App\Http\Requests\Iscrizioni;

use App\Http\Requests\Iscrizioni\Concerns\ScegliAnnoTesseramento;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Approvazione di una richiesta di iscrizione socio: generazione
 * contestuale della tessera (checkbox della modale) e delibera di
 * ammissione opzionale (numero/data, f.14 del piano vita sociale).
 * L'autorizzazione è gestita dalla RichiestaIscrizionePolicy nel controller.
 */
class ApprovaRichiestaIscrizioneRequest extends FormRequest
{
    use ScegliAnnoTesseramento;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'genera_tessera' => ['nullable', 'boolean'],
            'genera_quota' => ['nullable', 'boolean'],
            'delibera_numero' => ['nullable', 'string', 'max:50'],
            'delibera_data' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
            ...$this->regoleAnno(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->messaggiAnno();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['delibera_numero' => 'numero della delibera', 'delibera_data' => 'data della delibera'];
    }
}
