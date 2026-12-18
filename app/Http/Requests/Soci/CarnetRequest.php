<?php

namespace App\Http\Requests\Soci;

use App\Models\Carnet;
use App\Models\Evento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Creazione e modifica di un carnet nella scheda socio (issue #102).
 *
 * Gli ingressi già usati si indicano solo alla creazione (carnet cartaceo
 * portato nel gestionale): dopo li scala il check-in, e la modifica non li
 * tocca per non perdere un ingresso registrato nel frattempo. In modifica
 * il totale non può scendere sotto gli ingressi già usati (ricontrollato
 * sotto lock dal controller).
 */
class CarnetRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Autorizzazione via CarnetPolicy nel controller
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('ingressi_usati')) {
            $this->merge(['ingressi_usati' => 0]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $carnet = $this->carnet();
        $serie = ['nullable', 'uuid'];

        // Una serie di eventi ricorrenti del tenant (eventi.serie_id). In
        // modifica la serie già del carnet resta valida anche se i suoi
        // eventi sono stati eliminati: salvare le note non toglie la
        // restrizione
        if (! $carnet instanceof Carnet || $carnet->serie_id === null || $this->input('serie_id') !== $carnet->serie_id) {
            $serie[] = Rule::exists((new Evento)->getTable(), 'serie_id')
                ->where('associazione_id', Evento::currentAssociazioneId())
                ->whereNull('deleted_at');
        }

        $regole = [
            'ingressi_totali' => ['required', 'integer', 'min:1', 'max:1000'],
            'data_scadenza' => ['nullable', 'date'],
            'serie_id' => $serie,
            'note' => ['nullable', 'string', 'max:1000'],
        ];

        if (! $carnet instanceof Carnet) {
            $regole['ingressi_usati'] = ['required', 'integer', 'min:0', 'lte:ingressi_totali'];
        }

        return $regole;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $carnet = $this->carnet();

            if ($carnet instanceof Carnet && (int) $this->input('ingressi_totali') < $carnet->ingressi_usati) {
                $validator->errors()->add(
                    'ingressi_totali',
                    'Il carnet ha già '.$carnet->ingressi_usati.' ingressi usati: il totale non può essere inferiore.'
                );
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'ingressi_totali' => 'ingressi totali',
            'ingressi_usati' => 'ingressi già usati',
            'data_scadenza' => 'scadenza',
            'serie_id' => 'serie di eventi',
            'note' => 'note',
        ];
    }

    private function carnet(): ?Carnet
    {
        $carnet = $this->route('carnet');

        return $carnet instanceof Carnet ? $carnet : null;
    }
}
