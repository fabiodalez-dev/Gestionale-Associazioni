<?php

namespace App\Http\Requests\Economia;

use App\Models\CategoriaMovimento;
use App\Settings\AsdFiscoSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creazione/modifica di una categoria della prima nota (modalità ASD/SSD,
 * issue #83). Nome unico per tenant e tipo (vincolo di tenant esplicito:
 * Rule::unique non applica i global scope). Una categoria commerciale ha
 * un'aliquota (vuota = la predefinita); con l'aliquota 0 serve il codice
 * di esenzione. La percentuale detraibile vale solo per le uscite.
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

        if ($this->input('natura') !== AsdFiscoSettings::NATURA_COMMERCIALE) {
            $this->merge(['aliquota_iva' => null, 'natura_iva' => null]);
        } elseif ((string) $this->input('aliquota_iva') !== '0') {
            $this->merge(['natura_iva' => null]);
        }

        if ($this->input('tipo') !== CategoriaMovimento::TIPO_USCITA || ! filled($this->input('detraibilita_iva'))) {
            $this->merge(['detraibilita_iva' => 100]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $tenantId = session('associazione_id') ?? $this->user()?->associazione_id;
        $categoria = $this->route('categoria');

        return [
            'nome' => [
                'required',
                'string',
                'max:100',
                Rule::unique('categorie_movimento', 'nome')
                    ->where('associazione_id', $tenantId)
                    ->where('tipo', (string) $this->input('tipo'))
                    ->ignore($categoria instanceof CategoriaMovimento ? $categoria->id : null),
            ],
            'tipo' => [
                'required',
                Rule::in(CategoriaMovimento::TIPI),
                // Con movimenti registrati il tipo resta: un'entrata in una
                // categoria di uscite (o viceversa) non passerebbe più la
                // validazione della prima nota. Senza scope, come destroy:
                // contano anche i movimenti delle altre sedi
                function (string $attributo, mixed $valore, \Closure $fallisci) use ($categoria): void {
                    if (! $categoria instanceof CategoriaMovimento || $valore === $categoria->tipo) {
                        return;
                    }
                    if ($categoria->movimenti()->withoutGlobalScopes()->exists()) {
                        $fallisci('La categoria ha movimenti registrati: non si può cambiare da entrata a uscita o viceversa.');
                    } elseif ($categoria->ricorrenti()->withoutGlobalScopes()->exists()) {
                        $fallisci('La categoria è usata da un movimento ricorrente: non si può cambiare da entrata a uscita o viceversa.');
                    }
                },
            ],
            'natura' => ['required', Rule::in(array_keys(AsdFiscoSettings::NATURE))],
            'aliquota_iva' => ['nullable', Rule::in(array_map('strval', AsdFiscoSettings::ALIQUOTE_IVA))],
            'natura_iva' => ['nullable', 'required_if:aliquota_iva,0', Rule::in(array_keys(AsdFiscoSettings::NATURE_IVA))],
            'detraibilita_iva' => ['required', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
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
            'natura_iva.required_if' => "Con l'aliquota 0 indica il codice di esenzione o non imponibilità.",
        ];
    }
}
