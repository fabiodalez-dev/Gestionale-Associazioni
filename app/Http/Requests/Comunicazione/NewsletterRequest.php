<?php

namespace App\Http\Requests\Comunicazione;

use App\Models\ComunicazioneProgrammata;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Composizione newsletter da annunci (f.8): titolo (oggetto dell'email)
 * + selezione di annunci pubblicati del tenant. La verifica che gli
 * annunci siano pubblicati e del tenant corrente è nel NewsletterService.
 * L'autorizzazione (email.create) è nella NewsletterInviataPolicy::send.
 */
class NewsletterRequest extends FormRequest
{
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
            'titolo' => ['required', 'string', 'max:255'],
            'annunci' => ['required', 'array', 'min:1', 'max:20'],
            'annunci.*' => ['required', 'uuid'],
            'invia_dal' => ComunicazioneProgrammata::regoleOrario(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'annunci.required' => 'Seleziona almeno un annuncio pubblicato da includere.',
            'annunci.min' => 'Seleziona almeno un annuncio pubblicato da includere.',
            'invia_dal.date_format' => 'La data e l\'ora non sono valide.',
        ];
    }

    /** @return array<string, mixed> attributi di ComunicazioneProgrammata */
    public function perProgrammare(): array
    {
        $dati = $this->validated();

        return [
            'tipo' => ComunicazioneProgrammata::TIPO_NEWSLETTER,
            'oggetto' => $dati['titolo'],
            'annunci_ids' => array_values(array_unique($dati['annunci'])),
            'recipient_type' => 'all',
            'invia_dal' => $dati['invia_dal'] ?? null,
        ];
    }
}
