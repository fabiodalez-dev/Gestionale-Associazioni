<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Dopo quanti mesi una categoria di dati si può ridurre. Senza riga la
 * categoria non si tocca.
 */
class RegolaConservazione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** @var array<string, array{nome: string, da: string, cosa: string}> */
    public const CATEGORIE = [
        'soci_cessati' => [
            'nome' => 'Soci cessati',
            'da' => 'dalla data di cessazione',
            'cosa' => 'Restano nome, codice fiscale, data di nascita, date e numero di socio per il libro soci, con cariche, assemblee, quote e ricevute. Si cancellano contatti, indirizzo, tutore, foto, note, documenti, firme sui moduli, campi personalizzati, abilitazioni, storico delle email, accesso, recapiti da istruttore e nelle trattative, indirizzi IP di firme e consensi. L\'account del sito segue la sua regola qui sotto.',
        ],
        'domande_rifiutate' => [
            'nome' => 'Domande di iscrizione rifiutate',
            'da' => 'dalla decisione',
            'cosa' => 'Restano data ed esito. Si cancellano i dati del modulo e i motivi del rifiuto e del ricorso.',
        ],
        'beneficiari' => [
            'nome' => 'Beneficiari dei servizi',
            'da' => 'dall\'ultimo servizio ricevuto',
            'cosa' => 'Restano codice, tipo, numero di persone e servizi, per i conteggi. Si cancellano nome, recapito, note e tessera, e la scheda si chiude.',
        ],
        'fogli_viaggio' => [
            'nome' => 'Fogli di viaggio dei mezzi',
            'da' => 'dal rientro',
            'cosa' => 'Restano mezzo, date, chilometri e progetto. Si cancellano chi guidava e il motivo, che può contenere nomi.',
        ],
        'account_inutilizzati' => [
            'nome' => 'Account mai più usati',
            'da' => 'dall\'ultimo accesso o dall\'ultima prenotazione',
            'cosa' => 'Vale per gli account senza socio o con il socio già ridotto. L\'account si chiude e perde nome, email e telefono.',
        ],
    ];

    /** Sotto un anno non si scende: sono cancellazioni definitive. */
    public const MESI_MINIMI = 12;

    public const MESI_MASSIMI = 600;

    protected $table = 'regole_conservazione';

    protected $fillable = ['associazione_id', 'categoria', 'mesi'];

    protected function casts(): array
    {
        return ['mesi' => 'integer'];
    }
}
