<?php

namespace App\Http\Requests\Struttura;

use App\Services\Tessere\AnnoSociale;
use Illuminate\Validation\Rule;

/**
 * Per che anno valgono le tessere emesse prima dell'inizio dell'anno sociale
 * (issue #220): solo chi gestisce le configurazioni dell'associazione. Gli
 * anni già finiti non si toccano.
 */
class TessereEmessePrimaRequest extends ConfigurazioniRequest
{
    public const VALGONO_ANCORA = 'valgono_ancora';

    public const ANNO_PRIMA = 'anno_prima';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scelta' => ['required', Rule::in([self::VALGONO_ANCORA, self::ANNO_PRIMA])],
            'anno' => ['required', 'integer', 'max:2100', 'min:'.AnnoSociale::per($this->associazioneCorrente())->corrente()],
        ];
    }
}
