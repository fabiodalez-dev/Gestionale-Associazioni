<?php

namespace App\Http\Requests\Iscrizioni;

use App\Http\Requests\Iscrizioni\Concerns\ScegliAnnoTesseramento;
use App\Models\CandidatoSeduta;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Delibera di ammissione di una seduta: voto comune, esito e voto diverso per candidato. */
class RegistraAmmissioniRequest extends FormRequest
{
    use ScegliAnnoTesseramento;

    /** L'autorizzazione è nel controller, insieme a quella sulla riunione. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $voto = ['integer', 'between:0,1000'];

        return [
            'delibera_numero' => ['required', 'string', 'max:50'],
            'delibera_data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
            'favorevoli' => ['required', ...$voto],
            'contrari' => ['required', ...$voto],
            'astenuti' => ['required', ...$voto],
            'genera_tessera' => ['required', 'boolean'],
            'genera_quota' => ['required', 'boolean'],
            ...$this->regoleAnno(),
            'candidati' => ['required', 'array', 'max:500'],
            'candidati.*' => ['array:esito,motivo,conserva,favorevoli,contrari,astenuti'],
            'candidati.*.esito' => ['required', Rule::in(array_keys(CandidatoSeduta::ESITI))],
            // 255 è quanto tiene il motivo scritto sulla domanda
            'candidati.*.motivo' => ['nullable', 'required_if:candidati.*.esito,'.CandidatoSeduta::RESPINTO, 'string', 'max:255'],
            'candidati.*.conserva' => ['nullable', 'boolean'],
            'candidati.*.favorevoli' => ['nullable', 'required_with:candidati.*.contrari,candidati.*.astenuti', ...$voto],
            'candidati.*.contrari' => ['nullable', 'required_with:candidati.*.favorevoli,candidati.*.astenuti', ...$voto],
            'candidati.*.astenuti' => ['nullable', 'required_with:candidati.*.favorevoli,candidati.*.contrari', ...$voto],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $votoDiverso = 'Per un voto diverso scrivi favorevoli, contrari e astenuti.';

        return $this->messaggiAnno() + [
            'candidati.required' => 'In questa seduta non c\'è nessuna domanda.',
            'candidati.*.esito.required' => 'Scegli l\'esito per ogni candidato.',
            'candidati.*.motivo.required_if' => 'Scrivi il motivo per chi è respinto: gli viene comunicato.',
            'candidati.*.favorevoli.required_with' => $votoDiverso,
            'candidati.*.contrari.required_with' => $votoDiverso,
            'candidati.*.astenuti.required_with' => $votoDiverso,
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'delibera_numero' => 'numero della delibera', 'delibera_data' => 'data della delibera',
            'candidati.*.motivo' => 'motivo', 'candidati.*.favorevoli' => 'favorevoli', 'candidati.*.contrari' => 'contrari', 'candidati.*.astenuti' => 'astenuti',
        ];
    }
}
