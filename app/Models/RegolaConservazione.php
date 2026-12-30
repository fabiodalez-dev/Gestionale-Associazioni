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

    /** Sotto un anno non si scende: sono cancellazioni definitive. */
    private const ANNO = 12;

    /** @var array<string, array{nome: string, da: string, cosa: string, minimo: int}> */
    public const CATEGORIE = [
        'soci_cessati' => [
            'nome' => 'Soci cessati',
            'da' => 'dalla data di cessazione',
            'cosa' => 'Restano nome, codice fiscale, data di nascita, date e numero di socio per il libro soci, con cariche, assemblee, quote e ricevute. Si cancellano contatti, indirizzo, tutore, foto, note, documenti, firme sui moduli, campi personalizzati, abilitazioni, storico delle email, accesso, recapiti da istruttore e nelle trattative, indirizzi IP di firme e consensi. Le copie archiviate del libro soci non hanno l\'indirizzo e restano. L\'account del sito segue la sua regola qui sotto.',
            'minimo' => self::ANNO,
        ],
        'domande_rifiutate' => [
            'nome' => 'Domande di iscrizione rifiutate',
            'da' => 'dalla decisione',
            'cosa' => 'Restano data ed esito. Si cancellano i dati del modulo e i motivi del rifiuto e del ricorso. I motivi scritti negli allegati ai verbali restano lì.',
            'minimo' => self::ANNO,
        ],
        'schede_non_ammessi' => [
            'nome' => 'Schede di chi non è stato ammesso',
            'da' => 'dalla decisione',
            'cosa' => 'La scheda «Non ammesso» si cancella tutta, con i documenti. La domanda resta fra quelle rifiutate, con la sua regola.',
            'minimo' => 3,
        ],
        'beneficiari' => [
            'nome' => 'Beneficiari dei servizi',
            'da' => 'dall\'ultimo servizio ricevuto',
            'cosa' => 'Restano codice, tipo, numero di persone e servizi, per i conteggi. Si cancellano nome, recapito, note e tessera, e la scheda si chiude.',
            'minimo' => self::ANNO,
        ],
        'iban_rimborsi' => [
            'nome' => 'IBAN dei rimborsi ai volontari',
            'da' => 'dal pagamento o dal rifiuto',
            'cosa' => 'Si cancellano IBAN e intestatario del conto. Restano spese, importi, nota spese e prima nota.',
            'minimo' => 1,
        ],
        'fogli_viaggio' => [
            'nome' => 'Fogli di viaggio dei mezzi',
            'da' => 'dal rientro',
            'cosa' => 'Restano mezzo, date, chilometri e progetto. Si cancellano chi guidava e il motivo, che può contenere nomi.',
            'minimo' => self::ANNO,
        ],
        'account_inutilizzati' => [
            'nome' => 'Account mai più usati',
            'da' => 'dall\'ultimo accesso o dall\'ultima prenotazione',
            'cosa' => 'Vale per gli account senza socio o con il socio già ridotto. L\'account si chiude e perde nome, email e telefono.',
            'minimo' => self::ANNO,
        ],
        'partecipanti_eventi' => [
            'nome' => 'Partecipanti agli eventi',
            'da' => 'dalla fine dell\'evento',
            'cosa' => 'Restano le prenotazioni con posti, importi e presa visione. Si cancellano nome, codice fiscale e data di nascita scritti per ogni posto e il telefono lasciato per l\'uscita.',
            'minimo' => 1,
        ],
        'richieste_segreteria' => [
            'nome' => 'Richieste alla segreteria chiuse',
            'da' => 'dalla chiusura',
            'cosa' => 'La richiesta si cancella tutta, con i messaggi delle due parti e gli allegati.',
            'minimo' => 3,
        ],
        'appuntamenti' => [
            'nome' => 'Appuntamenti con la segreteria',
            'da' => 'dal giorno dell\'appuntamento',
            'cosa' => 'Si cancella l\'appuntamento con il motivo e il messaggio.',
            'minimo' => 1,
        ],
        'richieste_prestito' => [
            'nome' => 'Prestiti chiesti dai soci',
            'da' => 'dalla consegna, dal rifiuto o dalla rinuncia',
            'cosa' => 'Si cancella la richiesta con le note. Il prestito consegnato resta nello storico.',
            'minimo' => 3,
        ],
        'passaggi_consegne' => [
            'nome' => 'Passaggi di consegne chiusi',
            'da' => 'dalla chiusura',
            'cosa' => 'Si cancellano la lista e il verbale in PDF: se ti serve, scaricalo prima. Cariche e incarichi passati restano come sono.',
            'minimo' => 12,
        ],
        'candidature_volontari' => [
            'nome' => 'Candidature dei volontari chiuse',
            'da' => 'dalla decisione',
            'cosa' => 'La candidatura accolta o rifiutata si cancella tutta. La scheda e l\'iscrizione nel registro nate da quelle accolte restano.',
            'minimo' => 6,
        ],
    ];

    public const MESI_MASSIMI = 600;

    protected $table = 'regole_conservazione';

    protected $fillable = ['associazione_id', 'categoria', 'mesi'];

    protected function casts(): array
    {
        return ['mesi' => 'integer'];
    }
}
