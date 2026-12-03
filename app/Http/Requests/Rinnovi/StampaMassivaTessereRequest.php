<?php

namespace App\Http\Requests\Rinnovi;

use App\Http\Controllers\Rinnovi\StampaMassivaTessereController;
use App\Models\Tessera;
use App\Services\Tessere\FormatoStampaTessera;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Stampa massiva tessere in PDF (f.4): filtri della lista tessere
 * oppure selezione esplicita di id. Autorizzazione: tessere.view.
 */
class StampaMassivaTessereRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Tessera::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'anno' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'search' => ['nullable', 'string', 'max:255'],
            'stato' => ['nullable', 'string', 'max:30'],
            'ids' => ['nullable', 'array', 'max:'.StampaMassivaTessereController::MAX_TESSERE],
            'ids.*' => ['uuid'],
            'formato' => ['nullable', Rule::enum(FormatoStampaTessera::class)],
        ];
    }

    /** Formato di stampa richiesto (issue #47), A4 se assente. */
    public function formato(): FormatoStampaTessera
    {
        return FormatoStampaTessera::daValore($this->validated('formato'));
    }
}
