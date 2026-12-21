<?php

namespace App\Http\Requests\Asd;

use App\Models\IscrizioneCorso;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Iscrizione di un socio a un corso, dalla scheda del socio (modalità
 * ASD/SSD, issue #83).
 */
class IscrizioneCorsoRequest extends FormRequest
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
            'corso_id' => ['required', 'uuid', Rule::exists('corsi', 'id')->where('associazione_id', session('associazione_id'))->whereNull('deleted_at')],
            // Solo i piani in listino: uno disattivato dopo l'apertura del
            // form non genera nuove iscrizioni (le esistenti lo tengono)
            'piano_id' => ['nullable', 'uuid', Rule::exists('piani_abbonamento', 'id')->where('associazione_id', session('associazione_id'))->where('attivo', true)->whereNull('deleted_at')],
            'data_inizio' => ['nullable', 'date'],
            'periodi' => ['nullable', 'integer', 'min:1', 'max:52'],
            'genera_quota' => ['nullable', 'boolean'],
            // Servizi opzionali (fase 7): il form li invia per tutti i corsi
            // aperti, il controller tiene solo quelli del corso scelto e
            // CorsiService controlla che siano attivi. Il limite è solo una
            // protezione contro richieste enormi
            'servizi' => ['nullable', 'array', 'max:500'],
            'servizi.*' => ['uuid', 'distinct'],
            // Periodi datati dei centri estivi: come i servizi, il controller
            // tiene solo quelli del corso scelto
            'periodi_scelti' => ['nullable', 'array', 'max:500'],
            'periodi_scelti.*' => ['uuid', 'distinct'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'corso_id' => 'corso',
            'piano_id' => 'piano',
            'data_inizio' => 'data di inizio',
            'periodi' => 'numero di periodi',
            'servizi' => 'servizi',
            'periodi_scelti' => 'periodi',
            'note' => 'note',
        ];
    }

    /**
     * Stato richiesto dal cambio di stato (PUT).
     *
     * @return array<string, mixed>
     */
    public static function regoleStato(): array
    {
        return ['stato' => ['required', Rule::in(array_keys(IscrizioneCorso::STATI))]];
    }

    /**
     * Periodi scelti dal cambio dei periodi (PUT).
     *
     * @return array<string, mixed>
     */
    public static function regolePeriodi(): array
    {
        return [
            'periodi_scelti' => ['required', 'array', 'min:1', 'max:500'],
            'periodi_scelti.*' => ['uuid', 'distinct'],
        ];
    }
}
