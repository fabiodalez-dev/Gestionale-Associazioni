<?php

namespace App\Http\Requests\Istruttori;

use App\Models\Socio;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Creazione e modifica di un istruttore (#103). Con un socio collegato nome,
 * cognome e codice fiscale lasciati vuoti si prendono dal socio.
 * Autorizzazione via IstruttorePolicy nel controller.
 */
class IstruttoreRequest extends FormRequest
{
    private ?Socio $socio = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'codice_fiscale' => filled($this->input('codice_fiscale'))
                ? mb_strtoupper(trim((string) $this->input('codice_fiscale')))
                : null,
            'tariffa_oraria' => is_string($this->input('tariffa_oraria'))
                ? str_replace(',', '.', trim($this->input('tariffa_oraria')))
                : $this->input('tariffa_oraria'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $senzaSocio = blank($this->input('socio_id'));

        return [
            'socio_id' => ['nullable', 'uuid'],
            'nome' => [$senzaSocio ? 'required' : 'nullable', 'string', 'max:100'],
            'cognome' => [$senzaSocio ? 'required' : 'nullable', 'string', 'max:100'],
            'codice_fiscale' => ['nullable', 'string', 'size:16', 'regex:/^[A-Z0-9]{16}$/'],
            'qualifica' => ['nullable', 'string', 'max:150'],
            'disciplina' => ['nullable', 'string', 'max:150'],
            'tariffa_oraria' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'attivo' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nome.required' => 'Indica il nome oppure collega un socio.',
            'cognome.required' => 'Indica il cognome oppure collega un socio.',
            'codice_fiscale.size' => 'Il codice fiscale ha 16 caratteri.',
            'codice_fiscale.regex' => 'Il codice fiscale contiene solo lettere e cifre.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty() || blank($this->input('socio_id'))) {
                return;
            }

            // Il global scope del tenant fa sparire i soci di altre associazioni
            $this->socio = Socio::query()->find($this->input('socio_id'));
            if ($this->socio === null) {
                $v->errors()->add('socio_id', 'Il socio selezionato non è valido.');
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function datiIstruttore(): array
    {
        $testo = fn (string $campo) => filled($this->validated($campo)) ? trim((string) $this->validated($campo)) : null;

        return [
            'socio_id' => $this->socio?->id,
            'nome' => $testo('nome') ?? (string) $this->socio?->nome,
            'cognome' => $testo('cognome') ?? (string) $this->socio?->cognome,
            'codice_fiscale' => $this->validated('codice_fiscale') ?? ($this->socio?->codice_fiscale ? mb_strtoupper($this->socio->codice_fiscale) : null),
            'qualifica' => $testo('qualifica'),
            'disciplina' => $testo('disciplina'),
            'tariffa_oraria' => $this->validated('tariffa_oraria'),
            'attivo' => $this->boolean('attivo'),
            'note' => $testo('note'),
        ];
    }
}
