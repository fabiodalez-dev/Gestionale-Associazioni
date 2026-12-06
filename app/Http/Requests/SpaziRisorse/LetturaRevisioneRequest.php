<?php

namespace App\Http\Requests\SpaziRisorse;

use App\Models\Attrezzatura;
use App\Models\RevisioneInventarioLettura;
use App\Models\Spazio;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * Lettura dal vivo durante una revisione inventariale (issue #64): codice
 * letto, sorgente (fotocamera o lettore USB) e spazio in cui si conta.
 * Gli errori tornano in JSON, come per il check-in con la tessera.
 */
class LetturaRevisioneRequest extends FormRequest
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
            'codice' => ['required', 'string', 'max:255'],
            'sorgente' => ['required', Rule::in([RevisioneInventarioLettura::SORGENTE_USB, RevisioneInventarioLettura::SORGENTE_CAMERA])],
            'spazio_rilevato_id' => [
                'nullable',
                'uuid',
                Rule::exists((new Spazio)->getTable(), 'id')->where('associazione_id', Attrezzatura::currentAssociazioneId()),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'codice' => 'codice',
            'sorgente' => 'sorgente',
            'spazio_rilevato_id' => 'spazio',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'error' => $validator->errors()->first(),
            'errors' => $validator->errors()->toArray(),
            'code' => 'validation_error',
        ], 422));
    }
}
