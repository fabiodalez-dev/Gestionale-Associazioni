<?php

namespace App\Http\Requests\Email;

use App\Models\ComunicazioneProgrammata;
use App\Models\EmailQueue;
use App\Services\Email\EmailHtmlSanitizer;
use App\Services\Email\EmailTroppoLunga;
use App\Services\Email\RecipientSelector;
use App\Services\EventiVita\SociLontani;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StoreComunicazioneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('send', EmailQueue::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:500'],
            'corpo_html' => ['required', 'string'],
            'invia_dal' => ComunicazioneProgrammata::regoleOrario(),
            'recipient_type' => ['required', Rule::in(RecipientSelector::tipi())],
            'recipient_filter_id' => [
                Rule::requiredIf(fn () => in_array($this->input('recipient_type'), array_diff(RecipientSelector::tipi(), ['all']), true)),
                'nullable',
                // Per chi non si vede il filtro è il numero di mesi
                Rule::when($this->input('recipient_type') !== SociLontani::DESTINATARI, ['uuid']),
                function (string $campo, mixed $id, Closure $errore): void {
                    $tipo = $this->input('recipient_type');
                    if (is_string($tipo) && RecipientSelector::daPrescegliere($tipo) && RecipientSelector::prescelti($tipo, $id) === null) {
                        $errore('Quello che hai scelto non esiste più o non puoi vederlo.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'subject.required' => 'Oggetto e corpo email sono obbligatori.',
            'corpo_html.required' => 'Oggetto e corpo email sono obbligatori.',
            'invia_dal.date_format' => 'La data e l\'ora non sono valide.',
            'recipient_filter_id.required' => 'Seleziona il filtro destinatari.',
        ];
    }

    /** @return array<string, mixed> attributi di ComunicazioneProgrammata */
    public function perProgrammare(EmailHtmlSanitizer $sanitizer): array
    {
        $dati = $this->validated();
        $corpo = $sanitizer->clean($dati['corpo_html'], conId: true);
        // Un testo troppo lungo per la coda va rifiutato ora, non quando nessuno guarda
        if (strlen($corpo) > EmailTroppoLunga::MASSIMO_TESTO) {
            throw ValidationException::withMessages(['corpo_html' => 'Il testo è troppo lungo per un invio programmato: accorcialo.']);
        }

        return [
            'tipo' => ComunicazioneProgrammata::TIPO_COMUNICAZIONE,
            'oggetto' => $dati['subject'],
            'corpo_html' => $corpo,
            'recipient_type' => $dati['recipient_type'],
            'recipient_filter_id' => $dati['recipient_type'] === 'all' ? null : ($dati['recipient_filter_id'] ?? null),
            'invia_dal' => $dati['invia_dal'] ?? null,
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('subject'))) {
            $this->merge([
                'subject' => preg_replace('/[\x00-\x1F\x7F]/u', '', $this->input('subject')),
            ]);
        }
    }
}
