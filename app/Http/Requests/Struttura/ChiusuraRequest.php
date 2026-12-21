<?php

namespace App\Http\Requests\Struttura;

use App\Models\Chiusura;
use App\Rules\SedeNelPerimetro;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * Validazione di una chiusura (#34). Senza "al" la chiusura dura un giorno;
 * una chiusura annuale deve durare meno di un anno, altrimenti chiuderebbe
 * sempre. L'autorizzazione è nella ChiusuraPolicy, chiamata dal controller.
 */
class ChiusuraRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'al' => $this->filled('al') ? $this->input('al') : $this->input('dal'),
            'sede_id' => $this->filled('sede_id') ? $this->input('sede_id') : null,
            'annuale' => $this->boolean('annuale'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'descrizione' => ['required', 'string', 'max:150'],
            'dal' => ['required', 'date'],
            'al' => ['required', 'date', 'after_or_equal:dal'],
            'sede_id' => SedeNelPerimetro::regole(Chiusura::currentAssociazioneId()),
            'annuale' => ['boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->boolean('annuale')) {
                return;
            }

            $dal = Carbon::parse((string) $this->input('dal'));
            if (Carbon::parse((string) $this->input('al'))->gte($dal->copy()->addYear())) {
                $validator->errors()->add('al', 'Una chiusura che si ripete ogni anno deve durare meno di un anno.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'al.after_or_equal' => 'La fine della chiusura non può essere prima dell\'inizio.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'descrizione' => 'motivo',
            'dal' => 'dal',
            'al' => 'al',
            'sede_id' => 'sede',
        ];
    }
}
