<?php

namespace App\Http\Requests\Asd;

/**
 * Correzione di una riga di ore non ancora liquidata (modalità ASD/SSD,
 * issue #83). Stesse regole dell'inserimento; la data può mancare per le
 * ore di una lezione, che restano legate alla data della lezione. _riga
 * dice alla scheda quale modulo riaprire se la validazione fallisce.
 */
class ModificaOraIstruttoreRequest extends OraIstruttoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $regole = parent::rules();
        $regole['data'] = ['nullable', 'date', 'before_or_equal:'.today()->addYear()->toDateString()];
        $regole['_riga'] = ['nullable', 'string'];

        return $regole;
    }
}
