<?php

namespace App\Http\Requests\Quote;

use App\Models\PaymentGatewaySetting;
use App\Rules\Iban;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImpostazioniPagamentiRequest extends FormRequest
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
            'stripe_enabled' => ['sometimes', 'boolean'],
            'stripe_publishable_key' => ['nullable', 'string', 'max:255'],
            // Le secret sono opzionali: se lasciate vuote NON sovrascrivono quelle salvate
            'stripe_secret_key' => ['nullable', 'string', 'max:255'],
            'stripe_webhook_secret' => ['nullable', 'string', 'max:255'],
            'stripe_ricorrenti' => ['sometimes', 'boolean'],
            'paypal_enabled' => ['sometimes', 'boolean'],
            'paypal_client_id' => ['nullable', 'string', 'max:255'],
            'paypal_client_secret' => ['nullable', 'string', 'max:255'],
            'paypal_mode' => ['required', Rule::in(PaymentGatewaySetting::PAYPAL_MODES)],
            // Senza webhook id la firma dei webhook non è verificabile: obbligatorio se PayPal è abilitato
            'paypal_webhook_id' => [Rule::requiredIf(fn () => $this->boolean('paypal_enabled')), 'nullable', 'string', 'max:255'],
            'auto_attivazione_pagamento' => ['sometimes', 'boolean'],
            'satispay_enabled' => ['sometimes', 'boolean'],
            'satispay_mode' => ['sometimes', Rule::in(['live', 'sandbox'])],
            'satispay_codice' => ['nullable', 'string', 'alpha_num:ascii', 'max:20'],
            'rimborsi_online' => ['sometimes', 'boolean'],
            'valuta' => ['required', 'string', 'size:3', 'alpha'],
            'bonifico_attivo' => ['sometimes', 'boolean'],
            'bonifico_iban' => [Rule::requiredIf(fn () => $this->boolean('bonifico_attivo')), 'nullable', 'string', 'max:42', new Iban],
            'bonifico_intestatario' => ['nullable', 'string', 'max:70'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'bonifico_iban.required' => 'Per mostrare il bonifico serve l\'IBAN.',
            'paypal_webhook_id.required' => 'Il Webhook ID di PayPal è obbligatorio quando PayPal è abilitato: senza non è possibile verificare la firma dei webhook.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'stripe_enabled' => $this->boolean('stripe_enabled'),
            'paypal_enabled' => $this->boolean('paypal_enabled'),
            'auto_attivazione_pagamento' => $this->boolean('auto_attivazione_pagamento'),
            'valuta' => strtoupper((string) $this->input('valuta', 'EUR')),
        ]);
    }
}
