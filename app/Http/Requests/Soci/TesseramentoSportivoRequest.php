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
        $this->merge([
            'ente_tipo' => mb_strtoupper(trim((string) $this->input('ente_tipo', ''))),
            'ente_nome' => trim((string) $this->input('ente_nome', '')),
            'numero_tessera' => trim((string) $this->input('numero_tessera', '')) ?: null,
            'disciplina' => trim((string) $this->input('disciplina', '')) ?: null,
            // "2026-2027" e "2026 / 2027" diventano "2026/2027", così il filtro le unisce
            'stagione' => preg_replace('/\s*[\/\-]\s*/', '/', trim((string) $this->input('stagione', ''))) ?: null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ente_tipo' => ['required', Rule::in(array_keys(TesseramentoSportivo::TIPI_ENTE))],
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
