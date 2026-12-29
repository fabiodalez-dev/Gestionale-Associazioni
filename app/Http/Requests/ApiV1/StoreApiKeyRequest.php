<?php

namespace App\Http\Requests\ApiV1;

use App\Models\ApiKey;
use App\Services\ApiV1\PermessiApi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creazione chiave API dalla pagina amministrativa.
 */
class StoreApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->can('create', ApiKey::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nome' => ['required', 'string', 'max:255'],
            'scadenza' => ['nullable', 'date'],
            'permessi' => ['required', 'array', 'min:1'],
            'permessi.*' => ['string', Rule::in(PermessiApi::assegnabili($this->boolean('globale') && $this->user()?->isSuperAdmin() === true))],
            'globale' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nome.required' => 'Il nome della chiave è obbligatorio.',
            'permessi.required' => 'Seleziona almeno un permesso.',
            'permessi.*.in' => 'Permesso non valido per questa chiave.',
        ];
    }
}
