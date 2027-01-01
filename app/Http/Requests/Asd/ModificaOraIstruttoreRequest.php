<?php

namespace App\Http\Requests\Asd;

use App\Models\OraIstruttore;
use App\Support\OraItaliana;

/**
 * Correzione di una riga di ore non ancora liquidata (modalità ASD/SSD,
 * issue #83). Stesse regole dell'inserimento; la data può mancare per le
 * ore di una lezione, che restano legate alla data della lezione. _riga
 * dice alla scheda quale modulo riaprire se la validazione fallisce.
 *
 * Le ore di una lezione hanno la durata della lezione (10 minuti = 0,17
 * ore): per quelle righe il minimo è 0,01, così si possono correggere le
 * note senza toccare la durata. Le ore manuali restano da 0,25.
 */
class ModificaOraIstruttoreRequest extends OraIstruttoreRequest
{
    /** Ore minime di una riga che viene da una lezione. */
    public const MINIMO_ORE_LEZIONE = 0.01;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $regole = parent::rules();
        $regole['data'] = ['nullable', 'date', 'before_or_equal:'.OraItaliana::giorno()->addYear()->toDateString()];
        $regole['_riga'] = ['nullable', 'string'];

        $ora = $this->route('ora');
        if ($ora instanceof OraIstruttore && $ora->origine === OraIstruttore::ORIGINE_LEZIONE) {
            $regole['ore'] = ['required', 'numeric', 'min:'.self::MINIMO_ORE_LEZIONE, 'max:24'];
        }

        return $regole;
    }
}
