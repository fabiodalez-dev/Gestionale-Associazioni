<?php

namespace App\Http\Requests\FrontendPubblico;

use App\Services\Iscrizioni\FormIscrizioneService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;

/** Candidatura a una posizione da volontario: pochi dati e, per i minorenni, un genitore o tutore. */
class CandidaturaVolontarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Aperto a tutti: honeypot e limite di invii sono sulla rotta
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $nascita = $this->input('data_nascita');
        $minorenne = is_string($nascita) && strtotime($nascita) !== false && app(FormIscrizioneService::class)->isMinorenne($nascita);
        $tutore = $minorenne ? 'required' : 'exclude';

        return [
            'nome' => ['required', 'string', 'max:100'],
            'cognome' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:20', 'phone:INTERNATIONAL,IT'],
            'data_nascita' => ['required', 'date_format:Y-m-d', 'before:'.OraItaliana::oggi()->toDateString(), 'after:1900-01-01'],
            'tutore_nome' => [$tutore, 'string', 'max:150'],
            'tutore_telefono' => [$tutore, 'string', 'max:30', 'phone:INTERNATIONAL,IT'],
            'tutore_email' => [$tutore, 'email', 'max:255'],
            'messaggio' => ['nullable', 'string', 'max:1000'],
            'privacy' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['privacy.accepted' => __('Leggi l\'informativa sulla privacy e conferma per continuare.')];
    }
}
