<?php

namespace App\Services\ApiV1;

use App\Http\Middleware\ApiV1\AuthenticateApiV1;
use App\Models\Utente;

/**
 * Catalogo dei permessi dell'API v1 (#335): una voce per risorsa, con lettura
 * e scrittura separate. Ogni rotta /api/v1 usa uno di questi permessi e ogni
 * permesso ha almeno una rotta: lo controlla PermessiApiTest.
 *
 * «proprietario» è il permesso del gestionale che deve avere chi possiede un
 * token personale; tutti, se sono più di uno; null se basta un token valido.
 */
final class PermessiApi
{
    public const LETTURA = 'read';

    public const SCRITTURA = 'write';

    public const TUTTO = '*';

    /** Solo per credenziali globali, che restano verificate anche nel controller. */
    public const ASSOCIAZIONI = 'associazioni:read';

    /** Dati di tutta l'associazione: non li legge il token di chi è limitato ad alcune sedi. */
    private const DI_TUTTE_LE_SEDI = ['donazioni', 'donazioni.ricevute', 'moduli.risposte', 'protocollo', 'protocollo.allegati', 'verbali', 'verbali.pdf', 'registri.protocollo', 'registri.soci', 'banca', 'banca.abbinamenti'];

    /**
     * @var array<string, array{nome: string, azioni: array<string, array{descrizione: string, proprietario: string|list<string>|null}>}>
     */
    public const RISORSE = [
        'soci' => ['nome' => 'Soci', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco, ricerca e scheda, compreso il campo Note', 'proprietario' => 'soci.view'],
            self::SCRITTURA => ['descrizione' => 'Modifica dell\'anagrafica e dello stato', 'proprietario' => 'soci.update'],
        ]],
        'soci.note' => ['nome' => 'Note interne dei soci', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Appunti della segreteria nella scheda del socio', 'proprietario' => 'soci.view'],
            self::SCRITTURA => ['descrizione' => 'Aggiunta di una nota', 'proprietario' => 'soci.update'],
        ]],
        'iscrizioni' => ['nome' => 'Domande di iscrizione', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Campi del modulo, elenco e dettaglio con i dati inviati e i consensi', 'proprietario' => 'iscrizioni.view'],
            self::SCRITTURA => ['descrizione' => 'Campi del modulo e invio di nuove domande', 'proprietario' => 'iscrizioni.update'],
        ]],
        'tessere' => ['nome' => 'Tessere', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco, ricerca e dettaglio', 'proprietario' => 'tessere.view'],
        ]],
        // I PDF dicono più dell'elenco: foto e dati della scheda qui, codici fiscali e chi ha pagato nelle ricevute
        'tessere.pdf' => ['nome' => 'PDF delle tessere', 'azioni' => [
            self::LETTURA => ['descrizione' => 'La tessera come si stampa, con la foto e i dati scelti nel disegno', 'proprietario' => 'tessere.view'],
        ]],
        'quote' => ['nome' => 'Quote', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco e quote di un socio', 'proprietario' => 'quote.view'],
            self::SCRITTURA => ['descrizione' => 'Crea una quota da pagare', 'proprietario' => 'quote.create'],
        ]],
        'quote.pagamenti' => ['nome' => 'Pagamenti delle quote', 'azioni' => [
            self::SCRITTURA => ['descrizione' => 'Registra un pagamento già ricevuto e prepara il link per pagare online', 'proprietario' => 'quote.update'],
        ]],
        'quote.ricevute' => ['nome' => 'Ricevute delle quote', 'azioni' => [
            self::LETTURA => ['descrizione' => 'PDF delle ricevute emesse, con codice fiscale e dati di chi ha pagato', 'proprietario' => 'quote.view'],
        ]],
        'eventi' => ['nome' => 'Eventi', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco e dettaglio, con il solo numero dei partecipanti', 'proprietario' => 'eventi.view'],
        ]],
        'eventi.partecipanti' => ['nome' => 'Partecipanti agli eventi', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Nomi e numeri di socio nel dettaglio dell\'evento', 'proprietario' => 'eventi.view'],
        ]],
        'eventi.checkin' => ['nome' => 'Check-in agli eventi', 'azioni' => [
            self::SCRITTURA => ['descrizione' => 'Registra l\'ingresso di un socio', 'proprietario' => 'eventi.update'],
        ]],
        'prenotazioni' => ['nome' => 'Prenotazioni agli eventi', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco e dettaglio, con chi ha prenotato e i dati dei partecipanti', 'proprietario' => 'eventi.view'],
        ]],
        'annunci' => ['nome' => 'Annunci e convocazioni', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco e testo degli annunci della bacheca, compresi bozze e riservati ai soci', 'proprietario' => 'comunicazione.view'],
        ]],
        'donazioni' => ['nome' => 'Donazioni', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco e dettaglio; di quelle anonime non esce chi ha donato', 'proprietario' => 'economia.view'],
            self::SCRITTURA => ['descrizione' => 'Registra una donazione già ricevuta altrove, con il movimento in prima nota e la ricevuta', 'proprietario' => 'economia.create'],
        ]],
        'donazioni.ricevute' => ['nome' => 'Ricevute delle donazioni', 'azioni' => [
            self::LETTURA => ['descrizione' => 'PDF delle ricevute emesse, con nome e codice fiscale di chi ha donato; mai di quelle anonime', 'proprietario' => 'economia.view'],
        ]],
        'banca' => ['nome' => 'Estratto conto della banca', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Conti con il loro IBAN e numero di righe da abbinare, senza le causali', 'proprietario' => 'economia.view'],
            self::SCRITTURA => ['descrizione' => 'Importazione di un estratto conto o di singole righe', 'proprietario' => 'economia.create'],
        ]],
        'banca.abbinamenti' => ['nome' => 'Abbinamento delle righe della banca', 'azioni' => [
            self::SCRITTURA => ['descrizione' => 'Abbina le righe sicure: registra incassi e pagamenti di quote, fatture e rimborsi', 'proprietario' => 'economia.create'],
        ]],
        'moduli.risposte' => ['nome' => 'Moduli online', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco dei moduli e risposte ricevute, con i dati personali e i file', 'proprietario' => 'comunicazione.update'],
        ]],
        'attivita' => ['nome' => 'Attività della segreteria', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco di attività e promemoria interni', 'proprietario' => 'attivita.gestire'],
            self::SCRITTURA => ['descrizione' => 'Nuove attività, modifica e completamento', 'proprietario' => 'attivita.gestire'],
        ]],
        'protocollo.allegati' => ['nome' => 'Documenti del protocollo', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Scarico dei file allegati alle registrazioni', 'proprietario' => ['protocollo.view', 'verbali.view']],
        ]],
        'segreteria' => ['nome' => 'Richieste dei soci', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Richieste dei soci alla segreteria, con i messaggi e gli allegati', 'proprietario' => 'segreteria.view'],
            self::SCRITTURA => ['descrizione' => 'Risposte ai soci, che arrivano per email, incaricato e chiusura', 'proprietario' => 'segreteria.update'],
        ]],
        'appuntamenti' => ['nome' => 'Appuntamenti con la segreteria', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Agenda degli appuntamenti presi dai soci, con il motivo', 'proprietario' => 'segreteria.view'],
        ]],
        // Come RegistrazioneProtocolloPolicy: chi vede solo i verbali non legge la posta
        'protocollo' => ['nome' => 'Protocollo della corrispondenza', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco e dettaglio delle registrazioni, con i nomi degli allegati', 'proprietario' => ['protocollo.view', 'verbali.view']],
            self::SCRITTURA => ['descrizione' => 'Nuove registrazioni, che prendono un numero, i loro allegati, i termini e i collegamenti', 'proprietario' => 'verbali.create'],
        ]],
        'verbali' => ['nome' => 'Verbali', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco e dettaglio dei verbali, con le firme raccolte e i nomi degli allegati, ma senza il testo', 'proprietario' => 'verbali.view'],
        ]],
        'verbali.pdf' => ['nome' => 'PDF e allegati dei verbali', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Testo completo e allegati dei verbali approvati o firmati da tutti', 'proprietario' => 'verbali.view'],
        ]],
        // Divisi come nel gestionale: chi vede il protocollo può non vedere i soci, e il contrario
        'registri.protocollo' => ['nome' => 'Registro di protocollo archiviato', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Copie archiviate del registro di protocollo, con il PDF', 'proprietario' => ['protocollo.view', 'verbali.view']],
        ]],
        'registri.soci' => ['nome' => 'Libro soci e volontari archiviati', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Copie archiviate del libro soci e del registro dei volontari, con il PDF: contengono i codici fiscali di tutti', 'proprietario' => 'soci.view'],
        ]],
        'azioni-esterne' => ['nome' => 'Azioni esterne', 'azioni' => [
            self::SCRITTURA => ['descrizione' => 'Verifica il gettone di un\'azione esterna', 'proprietario' => null],
        ]],
        'associazioni' => ['nome' => 'Associazioni', 'azioni' => [
            self::LETTURA => ['descrizione' => 'Elenco delle associazioni, solo con una credenziale globale', 'proprietario' => null],
        ]],
    ];

    /** @return list<string> */
    public static function tutti(): array
    {
        $permessi = [];
        foreach (self::RISORSE as $risorsa => $voce) {
            foreach (array_keys($voce['azioni']) as $azione) {
                $permessi[] = $risorsa.':'.$azione;
            }
        }

        return $permessi;
    }

    /**
     * Quelli che si possono scegliere, compreso l'accesso totale.
     *
     * @return list<string>
     */
    public static function assegnabili(bool $globale): array
    {
        return [...array_filter(self::tutti(), fn (string $p): bool => $globale || $p !== self::ASSOCIAZIONI), self::TUTTO];
    }

    /**
     * Con l'accesso totale le altre voci non dicono niente di più.
     *
     * @param  array<int, string>  $scelti
     * @return list<string>
     */
    public static function ordina(array $scelti): array
    {
        return in_array(self::TUTTO, $scelti, true) ? [self::TUTTO] : array_values(array_intersect(self::tutti(), $scelti));
    }

    /**
     * Il permesso del gestionale chiesto a chi possiede il token: false se il permesso API non esiste, null se non serve.
     *
     * @return string|list<string>|false|null
     */
    public static function delProprietario(string $permesso): string|array|false|null
    {
        [$risorsa, $azione] = array_pad(explode(':', $permesso, 2), 2, '');
        $voce = self::RISORSE[$risorsa]['azioni'][$azione] ?? null;

        return $voce === null ? false : $voce['proprietario'];
    }

    public static function diTutteLeSedi(string $permesso): bool
    {
        return in_array(strtok($permesso, ':'), self::DI_TUTTE_LE_SEDI, true);
    }

    /**
     * Che cosa può fare davvero la credenziale, per GET /health. «eventi.write»
     * dice ancora se si può fare il check-in, come prima dei permessi separati.
     *
     * @return array<string, array{read: bool, write: bool}>
     */
    public static function accesso(ApiClientContext $client, ?Utente $proprietario = null): array
    {
        $tutti = self::tutti();
        $concesso = fn (string $permesso): bool => in_array($permesso, $tutti, true)
            && $client->hasPermesso($permesso)
            && ($permesso !== self::ASSOCIAZIONI || $client->isGlobale())
            && ($proprietario === null || AuthenticateApiV1::proprietarioHaPermesso($proprietario, $permesso));
        $accesso = [];
        foreach (array_keys(self::RISORSE) as $risorsa) {
            $accesso[$risorsa] = ['read' => $concesso($risorsa.':read'), 'write' => $concesso($risorsa.':write')];
        }
        $accesso['eventi']['write'] = $accesso['eventi.checkin']['write'];

        return $accesso;
    }
}
