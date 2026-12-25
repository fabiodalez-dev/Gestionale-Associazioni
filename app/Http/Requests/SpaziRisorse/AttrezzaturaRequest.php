<?php

namespace App\Http\Requests\SpaziRisorse;

use App\Models\Attrezzatura;
use App\Models\Spazio;
use App\Services\SpaziRisorse\CodiceAttrezzatura;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validazione creazione/modifica attrezzatura dell'inventario
 * (f.9 piano "Organizzazione 3").
 */
class AttrezzaturaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'spazio_id' => $this->filled('spazio_id') ? $this->input('spazio_id') : null,
            'valore_unitario' => $this->filled('valore_unitario')
                ? str_replace(',', '.', trim((string) $this->input('valore_unitario')))
                : null,
            'quantita' => $this->filled('quantita') ? $this->input('quantita') : 1,
            'codice_inventario' => $this->filled('codice_inventario')
                ? CodiceAttrezzatura::normalizza((string) $this->input('codice_inventario'))
                : null,
            'categoria' => $this->filled('categoria') ? trim((string) $this->input('categoria')) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $attrezzatura = $this->route('attrezzatura');

        return [
            'nome' => ['required', 'string', 'max:150'],
            // Vuoto in creazione: il codice ATT-000001 viene assegnato in automatico
            'codice_inventario' => [
                'nullable',
                'string',
                'max:40',
                'regex:/^[A-Z0-9][A-Z0-9._\/-]*$/',
                Rule::unique((new Attrezzatura)->getTable(), 'codice_inventario')
                    ->where('associazione_id', Attrezzatura::currentAssociazioneId())
                    ->ignore($attrezzatura instanceof Attrezzatura ? $attrezzatura->id : null),
            ],
            'categoria' => ['nullable', 'string', 'max:100'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            // Targa e chilometri sono di un pezzo solo
            'quantita' => ['required', 'integer', 'min:1', $attrezzatura instanceof Attrezzatura && $attrezzatura->mezzo ? 'max:1' : 'max:4294967295'],
            'valore_unitario' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'stato' => ['required', Rule::in(Attrezzatura::STATI)],
            'spazio_id' => [
                'nullable',
                'uuid',
                Rule::exists((new Spazio)->getTable(), 'id')
                    ->where('associazione_id', Attrezzatura::currentAssociazioneId()),
            ],
            'ubicazione' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'codice_inventario.regex' => 'Il codice inventario può contenere solo lettere, numeri e i simboli . _ / -',
            'quantita.max' => 'La quantità massima è :max. Per un mezzo è sempre 1.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome',
            'codice_inventario' => 'codice inventario',
            'categoria' => 'categoria',
            'descrizione' => 'descrizione',
            'quantita' => 'quantità',
            'valore_unitario' => 'valore unitario',
            'stato' => 'stato',
            'spazio_id' => 'spazio',
            'ubicazione' => 'ubicazione',
        ];
    }
}
