<?php

namespace App\Http\Requests\VolontariTurni;

use App\Models\Mansione;
use App\Rules\SedeNelPerimetro;
use Illuminate\Foundation\Http\FormRequest;

/** Mansione mostrata sul sito come posizione aperta. Autorizzazione nel controller. */
class PosizioneSitoRequest extends FormRequest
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
            'pubblica' => ['boolean'],
            'impegno' => ['nullable', 'string', 'max:200'],
            'cosa_serve' => ['nullable', 'string', 'max:500'],
            'sede_id' => SedeNelPerimetro::regole(Mansione::currentAssociazioneId()),
        ];
    }
}
