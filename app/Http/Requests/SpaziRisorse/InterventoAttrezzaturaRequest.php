<?php

namespace App\Http\Requests\SpaziRisorse;

use App\Http\Controllers\AllegatiController;
use App\Http\Requests\Quote\RegistraPagamentoRequest;
use App\Models\Attrezzatura;
use App\Models\ControlloAttrezzatura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Intervento fatto, con l'uscita in prima nota se si sceglie un metodo. */
class InterventoAttrezzaturaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['costo' => $this->filled('costo') ? str_replace(',', '.', trim((string) $this->input('costo'))) : null]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $attrezzatura = $this->route('attrezzatura');

        return [
            'controllo_id' => ['nullable', 'uuid', Rule::exists((new ControlloAttrezzatura)->getTable(), 'id')
                ->where('attrezzatura_id', $attrezzatura instanceof Attrezzatura ? $attrezzatura->id : null)],
            'descrizione' => ['required_without:controllo_id', 'nullable', 'string', 'max:150'],
            'data' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'costo' => ['nullable', 'required_with:metodo', 'numeric', $this->filled('metodo') ? 'min:0.01' : 'min:0', 'max:99999999.99'],
            'nota' => ['nullable', 'string', 'max:5000'],
            'prossima_data' => ['nullable', 'date_format:Y-m-d', 'after:data', 'before:2100-01-01'],
            'metodo' => ['nullable', Rule::in(RegistraPagamentoRequest::METODI_OFFLINE)],
            'pagato_il' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'file' => ['nullable', 'file', 'mimes:'.AllegatiController::ESTENSIONI, 'max:20480'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'descrizione.required_without' => 'Scrivi che cosa è stato fatto.',
            'costo.required_with' => 'Per l\'uscita in prima nota serve il costo.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['controllo_id' => 'controllo', 'prossima_data' => 'prossima data', 'pagato_il' => 'data del pagamento'];
    }
}
