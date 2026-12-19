<?php

namespace App\Http\Requests\CentriEstivi;

use App\Models\IscrizioneCentroEstivo;
use App\Models\Socio;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Iscrizione a un centro estivo (#112): il socio (solo alla creazione), i
 * periodi (almeno uno) e i servizi scelti. Che periodi e servizi siano del
 * centro e che ci siano posti lo controlla IscrizioniCentroEstivo.
 * Autorizzazione via CentroEstivoPolicy nel controller.
 */
class IscrizioneCentroEstivoRequest extends FormRequest
{
    private ?Socio $socio = null;

    public function authorize(): bool
    {
        return true;
    }

    private function nuova(): bool
    {
        return ! $this->route('iscrizione') instanceof IscrizioneCentroEstivo;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'socio_id' => [$this->nuova() ? 'required' : 'prohibited', 'uuid'],
            'periodi' => ['required', 'array', 'min:1', 'max:100'],
            'periodi.*' => ['uuid', 'distinct'],
            'servizi' => ['nullable', 'array', 'max:100'],
            'servizi.*' => ['uuid', 'distinct'],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'socio_id.required' => 'Scegli il socio da iscrivere.',
            'periodi.required' => 'Scegli almeno un periodo.',
            'periodi.min' => 'Scegli almeno un periodo.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty() || ! $this->nuova()) {
                return;
            }

            // Il global scope del tenant fa sparire i soci di altre associazioni
            $this->socio = Socio::query()->find($this->input('socio_id'));
            if ($this->socio === null || in_array($this->socio->stato, Socio::STATI_CESSATI, true)) {
                $v->errors()->add('socio_id', 'Il socio selezionato non è valido.');
            }
        });
    }

    public function socio(): Socio
    {
        return $this->socio ?? throw new \LogicException('Socio disponibile solo per una nuova iscrizione validata.');
    }

    /**
     * @return list<string>
     */
    public function periodoIds(): array
    {
        return array_values(array_map('strval', (array) $this->validated('periodi')));
    }

    /**
     * @return list<string>
     */
    public function servizioIds(): array
    {
        return array_values(array_map('strval', (array) ($this->validated('servizi') ?? [])));
    }

    public function note(): ?string
    {
        return filled($this->validated('note')) ? trim((string) $this->validated('note')) : null;
    }
}
