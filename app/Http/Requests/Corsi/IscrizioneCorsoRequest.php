<?php

namespace App\Http\Requests\Corsi;

use App\Models\Corso;
use App\Models\PianoCorso;
use App\Models\Socio;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Iscrizione di un socio a un corso (#111): il socio deve essere visibile
 * all'operatore (associazione e perimetro di sede), il piano del corso.
 * Posti, doppie iscrizioni e corso terminato li controlla il servizio sotto
 * lock. Autorizzazione via CorsoPolicy nel controller.
 */
class IscrizioneCorsoRequest extends FormRequest
{
    private ?Socio $socio = null;

    private ?PianoCorso $piano = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (blank($this->input('data_iscrizione'))) {
            $this->merge(['data_iscrizione' => now()->toDateString()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'socio_id' => ['required', 'uuid'],
            'piano_id' => ['required', 'uuid'],
            'data_iscrizione' => ['required', 'date', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'socio_id.required' => 'Scegli il socio da iscrivere.',
            'piano_id.required' => 'Scegli il piano tariffario.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            // Gli scope globali (associazione e sede) escludono i soci che
            // l'operatore non può vedere
            $this->socio = Socio::query()->find($this->input('socio_id'));
            if ($this->socio === null) {
                $v->errors()->add('socio_id', 'Il socio selezionato non è valido.');
            }

            $corso = $this->route('corso');
            $this->piano = $corso instanceof Corso ? $corso->piani()->find($this->input('piano_id')) : null;
            if ($this->piano === null) {
                $v->errors()->add('piano_id', 'Il piano selezionato non appartiene al corso.');
            }
        });
    }

    public function socio(): Socio
    {
        return $this->socio ?? throw new \LogicException('Richiesta non validata.');
    }

    public function piano(): PianoCorso
    {
        return $this->piano ?? throw new \LogicException('Richiesta non validata.');
    }
}
