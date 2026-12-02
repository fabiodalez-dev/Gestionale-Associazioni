<?php

namespace App\Http\Requests\Tessere;

use App\Http\Requests\CaricaLettureFileRequest;
use Illuminate\Validation\Rule;

/**
 * Check-in di un evento da un file del lettore (issue #66): evento
 * obbligatorio dell'associazione corrente, file .txt/.csv con tessere,
 * numeri tessera o socio e biglietti. Stessa autorizzazione del check-in
 * dal vivo (CheckinTesseraRequest).
 */
class CheckinFileRequest extends CaricaLettureFileRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        return (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin())
            || $user->can('eventi.update')
            || $user->can('tessere.view');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'evento_id' => [
                'required',
                'uuid',
                Rule::exists('eventi', 'id')
                    ->where('associazione_id', (string) session('associazione_id'))
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'evento_id.required' => 'Seleziona l\'evento prima di caricare il file.',
            'evento_id.exists' => 'Evento non valido per questa associazione.',
        ];
    }
}
