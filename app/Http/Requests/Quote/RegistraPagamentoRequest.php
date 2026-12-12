<?php

namespace App\Http\Requests\Quote;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegistraPagamentoRequest extends FormRequest
{
    public const METODI_OFFLINE = ['contanti', 'bonifico', 'carta', 'altro'];

    public const METODI_ONLINE = ['stripe', 'paypal'];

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
            'payment_method' => ['required', Rule::in([...self::METODI_OFFLINE, ...self::METODI_ONLINE])],
            // Obbligatoria solo per i metodi offline; per i metodi online viene generato un link
            'payment_date' => ['required_if:payment_method,'.implode(',', self::METODI_OFFLINE), 'nullable', 'date'],
            // Chi ha pagato, per la ricevuta (modalità ASD/SSD, fase 6): es. il
            // genitore di un socio minorenne. Ignorato con la modalità spenta
            // Il codice fiscale da solo andrebbe perso: serve il nome
            'pagante_nome' => ['nullable', 'string', 'max:200', 'required_with:pagante_codice_fiscale'],
            'pagante_codice_fiscale' => ['nullable', 'string', 'max:16', 'codice_fiscale'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('pagante_codice_fiscale')) {
            $cf = strtoupper(trim((string) $this->input('pagante_codice_fiscale')));
            $this->merge(['pagante_codice_fiscale' => $cf === '' ? null : $cf]);
        }
    }

    /**
     * Pagante indicato nel form, null se il nome è vuoto.
     *
     * @return array{nome: string, codice_fiscale: string|null}|null
     */
    public function pagante(): ?array
    {
        $nome = trim((string) $this->validated('pagante_nome'));

        return $nome !== '' ? [
            'nome' => $nome,
            'codice_fiscale' => $this->validated('pagante_codice_fiscale') !== null ? (string) $this->validated('pagante_codice_fiscale') : null,
        ] : null;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'pagante_nome' => 'nome di chi ha pagato',
            'pagante_codice_fiscale' => 'codice fiscale del pagante',
        ];
    }

    public function isOnlineMethod(): bool
    {
        return in_array($this->input('payment_method'), self::METODI_ONLINE, true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payment_method.required' => 'Seleziona un metodo di pagamento.',
            'payment_method.in' => 'Metodo di pagamento non valido.',
            'payment_date.required_if' => 'Inserisci la data di pagamento.',
        ];
    }
}
