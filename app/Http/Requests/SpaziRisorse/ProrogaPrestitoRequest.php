<?php

namespace App\Http\Requests\SpaziRisorse;

use App\Models\PrestitoAttrezzatura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Proroga di un prestito (#37): la nuova data non può essere prima della
 * restituzione prevista attuale né prima di oggi (prestito in ritardo). L'autorizzazione (policy update) è nel
 * controller.
 */
class ProrogaPrestitoRequest extends FormRequest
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
        $prestito = $this->route('prestito');
        $attuale = $prestito instanceof PrestitoAttrezzatura
            ? $prestito->restituzione_prevista->toDateString()
            : 'today';

        return [
            'nuova_data' => [
                'required', 'date', 'after_or_equal:'.$attuale,
                // Un prestito in ritardo non si proroga a una data già passata:
                // resterebbe in ritardo con una "proroga" nel registro
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $data = strtotime((string) $value);
                    if ($data !== false && $data < OraItaliana::giorno()->getTimestamp()) {
                        $fail('La proroga non può fissare la restituzione in una data già passata.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nuova_data.after_or_equal' => 'La proroga non può anticipare la restituzione prevista.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['nuova_data' => 'nuova data di restituzione'];
    }
}
