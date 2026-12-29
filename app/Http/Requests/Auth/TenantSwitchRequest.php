<?php

namespace App\Http\Requests\Auth;

use App\Models\Utente;
use App\Services\Struttura\QuadroAssociazioni;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TenantSwitchRequest extends FormRequest
{
    /**
     * Solo il super_admin può cambiare il contesto associazione.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof Utente && $user->isSuperAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Vuoto = vista globale (nessun tenant selezionato)
            'associazione_id' => ['nullable', 'uuid'],
            // Dal quadro delle associazioni: la pagina del numero scelto
            'verso' => ['nullable', 'string', Rule::in(array_keys(QuadroAssociazioni::VOCI))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'associazione_id.uuid' => 'Associazione non valida.',
        ];
    }
}
