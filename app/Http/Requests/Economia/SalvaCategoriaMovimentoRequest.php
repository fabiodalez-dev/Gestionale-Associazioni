<?php

namespace App\Http\Requests\Economia;

use App\Models\CategoriaMovimento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creazione/modifica di una categoria della prima nota (#114). Nome unico
 * per tenant e tipo (vincolo di tenant esplicito: Rule::unique non applica i
 * global scope). Una categoria commerciale ha un'aliquota IVA; con aliquota 0
 * serve il codice di esenzione o non imponibilità.
 */
class SalvaCategoriaMovimentoRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Autorizzazione gestita dalla CategoriaMovimentoPolicy nel controller
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Le categorie dei movimenti automatici tengono nome e tipo
        $categoria = $this->route('categoria');
        if ($categoria instanceof CategoriaMovimento && $categoria->isAutomatica()) {
            $this->merge(['nome' => $categoria->nome, 'tipo' => $categoria->tipo]);
        }

        if ($this->input('natura') !== CategoriaMovimento::NATURA_COMMERCIALE) {
            $this->merge(['aliquota_iva' => null, 'natura_iva' => null]);
        } elseif ((string) $this->input('aliquota_iva') !== '0') {
            $this->merge(['natura_iva' => null]);
        }

        if (! filled($this->input('detraibilita_iva'))) {
            $this->merge(['detraibilita_iva' => 100]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $tenantId = session('associazione_id') ?? $this->user()?->associazione_id;
        /** @var CategoriaMovimento|null $categoria */
        $categoria = $this->route('categoria');

        return [
            'nome' => [
                'required',
                'string',
                'max:100',
                Rule::unique('categorie_movimento', 'nome')
                    ->where('associazione_id', $tenantId)
                    ->where('tipo', (string) $this->input('tipo'))
                    ->ignore($categoria?->id),
            ],
            'tipo' => ['required', Rule::in(CategoriaMovimento::TIPI)],
            'natura' => ['required', Rule::in(CategoriaMovimento::NATURE)],
            'aliquota_iva' => [
                'nullable',
                'required_if:natura,'.CategoriaMovimento::NATURA_COMMERCIALE,
                Rule::in(array_map('strval', CategoriaMovimento::ALIQUOTE_IVA)),
            ],
            'natura_iva' => [
                'nullable',
                'required_if:aliquota_iva,0',
                Rule::in(array_keys(CategoriaMovimento::NATURE_IVA)),
            ],
            'detraibilita_iva' => ['required', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome',
            'tipo' => 'tipo',
            'natura' => 'natura',
            'aliquota_iva' => 'aliquota IVA',
            'natura_iva' => 'codice di esenzione',
            'detraibilita_iva' => 'IVA detraibile',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nome.unique' => 'Esiste già una categoria con questo nome e tipo.',
            'aliquota_iva.required_if' => "Per una categoria commerciale indica l'aliquota IVA.",
            'natura_iva.required_if' => "Con l'aliquota 0 indica il codice di esenzione o non imponibilità.",
        ];
    }
}
