<?php

namespace App\Http\Requests\Quote;

use App\Models\Quota;
use Illuminate\Validation\Rule;

/**
 * Stesse regole della creazione (parità legacy: il form di modifica
 * riusa gli stessi campi del form di creazione). Dalla scheda del socio
 * (`da=socio`) la quota non può passare a un altro socio.
 */
class UpdateQuotaRequest extends StoreQuotaRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $regole = parent::rules();
        $quota = $this->route('quota');

        if ($this->input('da') === 'socio' && $quota instanceof Quota) {
            $regole['socio_id'][] = Rule::in([$quota->socio_id]);
        }

        if ($quota instanceof Quota) {
            // La categoria di prima va sempre bene; una nuova solo finché non ha effetti
            $regole['categoria'] = ['sometimes', 'required', Rule::in($quota->categoriaModificabile() ? [...Quota::CATEGORIE_A_MANO, $quota->categoria] : [$quota->categoria])];
        }

        return $regole;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return parent::messages() + ['socio_id.in' => 'Dalla scheda del socio la quota non può passare a un altro socio.', 'categoria.in' => 'La categoria di questa quota non si può cambiare: è pagata, o nasce da un\'attività.'];
    }
}
