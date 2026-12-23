<?php

namespace App\Http\Requests\Relazioni;

use App\Models\ContattoEsterno;
use App\Rules\Iban;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creazione/modifica contatto esterno del mini-CRM (f.21 del piano
 * "Organizzazione 3"): tipo, ragione sociale/nome, referente, recapiti,
 * note e tag liberi. Autorizzazione via ContattoEsternoPolicy nel controller.
 */
class ContattoEsternoRequest extends FormRequest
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
            'tipo' => ['required', Rule::in(ContattoEsterno::TIPI)],
            'nome' => ['required', 'string', 'max:200'],
            'referente' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:5000'],
            'tag' => ['nullable', 'string', 'max:500'],
            'partita_iva' => ['nullable', 'string', 'max:28', 'regex:/^[A-Za-z0-9]+$/'],
            'codice_fiscale' => ['nullable', 'string', 'regex:/^([A-Za-z0-9]{16}|\d{11})$/'],
            'indirizzo' => ['nullable', 'string', 'max:60'],
            'cap' => ['nullable', 'digits:5'],
            'comune' => ['nullable', 'string', 'max:60'],
            'provincia' => ['nullable', 'alpha', 'size:2'],
            'nazione' => ['nullable', 'alpha', 'size:2'],
            'codice_destinatario' => ['nullable', 'alpha_num:ascii', 'min:6', 'max:7'],
            'pec' => ['nullable', 'email', 'max:255'],
            'iban' => ['nullable', 'string', 'max:34', new Iban],
        ];
    }

    /**
     * Attributi pronti per il salvataggio: i tag arrivano come stringa
     * separata da virgole e diventano un array JSON normalizzato.
     *
     * @return array<string, mixed>
     */
    public function datiContatto(): array
    {
        return [
            'tipo' => $this->validated('tipo'),
            'nome' => $this->validated('nome'),
            'referente' => $this->validated('referente'),
            'email' => $this->validated('email'),
            'telefono' => $this->validated('telefono'),
            'note' => $this->validated('note'),
            'tag' => $this->tagNormalizzati(),
            ...$this->datiFiscali(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $maiuscoli = [];
        foreach (['partita_iva', 'codice_fiscale', 'provincia', 'nazione', 'codice_destinatario', 'iban'] as $campo) {
            if (is_string($this->input($campo))) {
                $maiuscoli[$campo] = strtoupper((string) preg_replace('/\s+/', '', $this->input($campo))) ?: null;
            }
        }
        $this->merge($maiuscoli);
    }

    /**
     * Dati per le fatture: solo quelli presenti nel modulo inviato.
     *
     * @return array<string, mixed>
     */
    private function datiFiscali(): array
    {
        $dati = $this->safe()->only(['partita_iva', 'codice_fiscale', 'indirizzo', 'cap', 'comune', 'provincia', 'nazione', 'codice_destinatario', 'pec', 'iban']);
        if (array_key_exists('nazione', $dati)) {
            $dati['nazione'] ??= 'IT';
        }

        return $dati;
    }

    /**
     * @return list<string>
     */
    private function tagNormalizzati(): array
    {
        $raw = (string) ($this->validated('tag') ?? '');

        $tags = array_filter(array_map('trim', explode(',', $raw)), fn ($t) => $t !== '');

        // Deduplica preservando l'ordine (array_slice reindicizza), max 20 etichette
        return array_slice(array_unique($tags), 0, 20);
    }
}
