<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Voce del registro delle attività di trattamento (art. 30 GDPR).
 */
class TrattamentoDati extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /**
     * Voci comuni a quasi tutte le associazioni, da adattare.
     *
     * @var list<array<string, string>>
     */
    public const TIPICI = [
        ['nome' => 'Gestione dei soci', 'finalita' => 'Iscrizione, libro soci, quote, convocazioni e vita associativa.', 'base_giuridica' => 'Contratto associativo (art. 6.1.b) e obblighi di legge (art. 6.1.c)', 'interessati' => 'Soci, tutori dei soci minorenni', 'dati' => 'Dati anagrafici e di contatto, quote, cariche, presenze', 'destinatari' => 'Consulente fiscale, fornitore del gestionale', 'conservazione' => 'Durata del rapporto e 10 anni dalla cessazione'],
        ['nome' => 'Contabilità e donazioni', 'finalita' => 'Prima nota, ricevute, fatture, comunicazioni fiscali.', 'base_giuridica' => 'Obblighi di legge (art. 6.1.c)', 'interessati' => 'Soci, donatori, fornitori', 'dati' => 'Dati anagrafici e fiscali, importi, coordinate bancarie', 'destinatari' => 'Agenzia delle entrate, consulente fiscale, banche e circuiti di pagamento', 'conservazione' => '10 anni'],
        ['nome' => 'Volontari', 'finalita' => 'Registro dei volontari, assicurazione, turni, rimborsi spese.', 'base_giuridica' => 'Obblighi di legge (art. 6.1.c)', 'interessati' => 'Volontari', 'dati' => 'Dati anagrafici, residenza, periodi di attività, rimborsi', 'destinatari' => 'Compagnia di assicurazione', 'conservazione' => '10 anni dalla cessazione'],
        ['nome' => 'Newsletter e comunicazioni', 'finalita' => 'Invio di notizie e inviti.', 'base_giuridica' => 'Consenso (art. 6.1.a)', 'interessati' => 'Iscritti alla newsletter', 'dati' => 'Nome, email', 'destinatari' => 'Fornitore del servizio email', 'conservazione' => 'Fino alla revoca del consenso'],
        ['nome' => 'Foto e video degli eventi', 'finalita' => 'Documentare e promuovere le attività.', 'base_giuridica' => 'Consenso (art. 6.1.a)', 'interessati' => 'Partecipanti agli eventi', 'dati' => 'Immagini', 'destinatari' => 'Visitatori del sito e dei social', 'conservazione' => 'Fino alla revoca del consenso'],
        ['nome' => 'Certificati medici sportivi', 'finalita' => 'Verifica dell\'idoneità all\'attività sportiva.', 'base_giuridica' => 'Obblighi di legge (artt. 6.1.c e 9.2)', 'interessati' => 'Atleti', 'dati' => 'Dati sulla salute: idoneità e scadenza', 'destinatari' => 'Enti di affiliazione, se richiesto', 'conservazione' => 'Da definire secondo le regole dell\'ente di affiliazione'],
        ['nome' => 'Beneficiari dei servizi', 'finalita' => 'Dare aiuti e servizi a persone e famiglie, e contarli per rendiconti e bilancio sociale.', 'base_giuridica' => 'Da stabilire con chi segue la privacy: possono esserci dati particolari (artt. 6 e 9)', 'interessati' => 'Persone e nuclei aiutati', 'dati' => 'Codice, numero di persone, servizi ricevuti; nome e recapito se l\'associazione li tiene', 'destinatari' => 'Volontari incaricati; agli enti finanziatori solo numeri', 'conservazione' => 'Da definire, a partire dall\'ultimo servizio'],
        ['nome' => 'Schede dei minori', 'finalita' => 'Sicurezza dei minori durante corsi e centri estivi: allergie, contatti, ritiro.', 'base_giuridica' => 'Consenso esplicito di chi esercita la responsabilità genitoriale (artt. 6.1.a e 9.2.a)', 'interessati' => 'Soci minorenni, persone autorizzate al ritiro', 'dati' => 'Dati sulla salute, contatti di emergenza, entrate e uscite', 'destinatari' => 'Istruttori ed educatori incaricati', 'conservazione' => 'Fino a 30 giorni dopo la fine dei corsi, al massimo 13 mesi'],
    ];

    protected $table = 'trattamenti_dati';

    protected $fillable = [
        'associazione_id',
        'nome',
        'finalita',
        'base_giuridica',
        'interessati',
        'dati',
        'destinatari',
        'trasferimenti',
        'conservazione',
        'misure',
        'rivisto_il',
    ];

    protected function casts(): array
    {
        return [
            'rivisto_il' => 'date',
        ];
    }
}
