<?php

namespace App\Http\Requests\Registro;

use App\Models\Cessazione;
use App\Models\RichiestaRecesso;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Registrazione di una cessazione formale (f.15): tipo, data, motivo
 * ed eventuale delibera. Il socio deve appartenere al tenant corrente.
 * L'autorizzazione fine è della CessazionePolicy nel controller.
 */
class StoreCessazioneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Cessazione::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'socio_id' => [
                'required',
                'uuid',
                Rule::exists('soci', 'id')
                    ->where('associazione_id', session('associazione_id'))
                    ->whereNull('deleted_at'),
            ],
            'tipo' => ['required', Rule::in(Cessazione::TIPI)],
            'data' => ['required', 'date', Rule::when($this->dimissioniOnline(), ['before_or_equal:'.now('Europe/Rome')->toDateString()])],
            'motivo' => ['nullable', 'string', 'max:2000'],
            'delibera_numero' => ['nullable', 'string', 'max:50'],
            'delibera_data' => ['nullable', 'date'],
            'recesso_id' => ['nullable', 'uuid'],
            'chiudi_registro' => ['boolean'],
        ];
    }

    /** Il socio ha una richiesta online aperta: gli si scrive da quando vale l'uscita, e deve essere vero. */
    private function dimissioniOnline(): bool
    {
        $socio = $this->input('socio_id');

        return $this->input('tipo') === Cessazione::TIPO_DIMISSIONI && is_string($socio)
            && RichiestaRecesso::query()->aperte()->where('socio_id', $socio)->exists();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'socio_id.exists' => 'Il socio selezionato non appartiene all\'associazione corrente.',
            'data.before_or_equal' => 'La cessazione vale appena la registri: il socio perde subito tessera e accesso. Se le dimissioni valgono da un altro giorno, registrala quel giorno. La richiesta resta qui.',
            'tipo.in' => 'Tipo di cessazione non valido.',
        ];
    }
}
