<?php

namespace App\Http\Requests\Asd;

use App\Models\Istruttore;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Anagrafica e compenso di un istruttore (modalità ASD/SSD, issue #83,
 * fase 4). Autorizzazione nel controller (IstruttorePolicy).
 */
class IstruttoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('codice_fiscale'))) {
            $this->merge(['codice_fiscale' => mb_strtoupper(trim($this->input('codice_fiscale')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'socio_id' => ['nullable', 'uuid', Rule::exists('soci', 'id')->where('associazione_id', session('associazione_id'))->whereNull('deleted_at')],
            'nome' => ['required', 'string', 'max:100'],
            'cognome' => ['required', 'string', 'max:100'],
            'codice_fiscale' => ['nullable', 'string', 'size:16', 'regex:/^[A-Z0-9]{16}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'qualifica' => ['nullable', 'string', 'max:150'],
            'tipo_rapporto' => ['required', Rule::in(array_keys(Istruttore::TIPI_RAPPORTO))],
            'tipo_compenso' => ['required', Rule::in(array_keys(Istruttore::TIPI_COMPENSO))],
            'tariffa_oraria' => [
                'nullable', 'numeric', 'min:0', 'max:999999.99',
                'required_if:tipo_compenso,'.Istruttore::COMPENSO_ORARIO.','.Istruttore::COMPENSO_FISSO_LEZIONE,
            ],
            'percentuale' => ['nullable', 'numeric', 'min:0', 'max:100', 'required_if:tipo_compenso,'.Istruttore::COMPENSO_PERCENTUALE],
            'attivo' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function dati(): array
    {
        $dati = $this->validated();
        $dati['attivo'] = $this->boolean('attivo');

        return $dati;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'socio_id' => 'socio',
            'nome' => 'nome',
            'cognome' => 'cognome',
            'codice_fiscale' => 'codice fiscale',
            'email' => 'email',
            'telefono' => 'telefono',
            'qualifica' => 'qualifica',
            'tipo_rapporto' => 'tipo di rapporto',
            'tipo_compenso' => 'tipo di compenso',
            'tariffa_oraria' => 'tariffa',
            'percentuale' => 'percentuale',
            'note' => 'note',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'codice_fiscale.regex' => 'Il codice fiscale ha 16 caratteri tra lettere e numeri.',
            'tariffa_oraria.required_if' => 'Indica la tariffa: per ora con il compenso a ore, per lezione con il compenso fisso.',
            'percentuale.required_if' => 'Indica la percentuale sugli incassi dei corsi.',
        ];
    }
}
