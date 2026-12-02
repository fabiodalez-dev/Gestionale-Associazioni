<?php

namespace App\Http\Requests\SpaziRisorse;

use App\Models\Attrezzatura;
use App\Models\Sede;
use App\Models\Spazio;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Apertura di una revisione inventariale (issue #64): nome e perimetro
 * facoltativo (sede, categoria, spazio, ubicazione).
 */
class RevisioneInventarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $vuotoANull = fn (string $campo) => $this->filled($campo) ? trim((string) $this->input($campo)) : null;

        $this->merge([
            'sede_id' => $vuotoANull('sede_id'),
            'filtro_categoria' => $vuotoANull('filtro_categoria'),
            'filtro_spazio_id' => $vuotoANull('filtro_spazio_id'),
            'filtro_ubicazione' => $vuotoANull('filtro_ubicazione'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $associazioneId = Attrezzatura::currentAssociazioneId();

        return [
            'nome' => ['required', 'string', 'max:150'],
            'sede_id' => [
                'nullable',
                'uuid',
                Rule::exists((new Sede)->getTable(), 'id')->where('associazione_id', $associazioneId),
            ],
            'filtro_categoria' => ['nullable', 'string', 'max:100'],
            'filtro_spazio_id' => [
                'nullable',
                'uuid',
                Rule::exists((new Spazio)->getTable(), 'id')->where('associazione_id', $associazioneId),
            ],
            'filtro_ubicazione' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome',
            'sede_id' => 'sede',
            'filtro_categoria' => 'categoria',
            'filtro_spazio_id' => 'spazio',
            'filtro_ubicazione' => 'ubicazione',
        ];
    }
}
