<?php

namespace App\Http\Requests\Soci;

use App\Models\TesseramentoSportivo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Aggiunta e modifica di un tesseramento sportivo dalla scheda socio (#100).
 * L'ente è un nome libero con il suo tipo; la stagione un'etichetta come
 * 2026/2027 (o un anno solo, per le discipline che seguono l'anno solare).
 */
class TesseramentoSportivoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // autorizzazione via SocioPolicy nel controller
    }

    protected function prepareForValidation(): void
    {
        // Solo le stringhe si normalizzano: un array (ente_nome[]=…) resta
        // com'è e lo rifiuta la regola string, invece di un "Array to string
        // conversion" che diventerebbe un errore 500
        $testo = fn (string $campo): mixed => is_string($valore = $this->input($campo, '')) ? trim($valore) : $valore;
        // Vuoto diventa null, ma "0" è un numero di tessera valido
        $facoltativo = fn (mixed $valore): mixed => $valore === '' ? null : $valore;

        $enteTipo = $testo('ente_tipo');
        $stagione = $testo('stagione');

        $this->merge([
            'ente_tipo' => is_string($enteTipo) ? mb_strtoupper($enteTipo) : $enteTipo,
            'ente_nome' => $testo('ente_nome'),
            'numero_tessera' => $facoltativo($testo('numero_tessera')),
            'disciplina' => $facoltativo($testo('disciplina')),
            // "2026-2027" e "2026 / 2027" diventano "2026/2027", così il filtro le unisce
            'stagione' => $facoltativo(is_string($stagione) ? preg_replace('/\s*[\/\-]\s*/', '/', $stagione) : $stagione),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ente_tipo' => ['bail', 'required', 'string', Rule::in(array_keys(TesseramentoSportivo::TIPI_ENTE))],
            'ente_nome' => ['required', 'string', 'max:150'],
            'numero_tessera' => ['nullable', 'string', 'max:50'],
            'disciplina' => ['nullable', 'string', 'max:100'],
            'stagione' => ['nullable', 'string', 'max:20', 'regex:/^\d{4}(\/\d{4})?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'stagione.regex' => 'Scrivi la stagione come 2026/2027, oppure solo l\'anno.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'ente_tipo' => 'tipo di ente',
            'ente_nome' => 'ente',
            'numero_tessera' => 'numero di tessera',
        ];
    }
}
