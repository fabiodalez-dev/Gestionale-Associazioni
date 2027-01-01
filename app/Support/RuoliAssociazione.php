<?php

namespace App\Support;

/**
 * Matrice ruoli × permessi dell'applicazione: unica fonte usata da RolesSeeder,
 * dalla pagina "Ruoli e permessi" e dai test.
 *
 * Permessi nel formato {modulo}.{azione} (spatie/laravel-permission, guard web).
 * Ruoli di sistema (colonna utenti.ruolo): super_admin, admin_associazione, operatore.
 * Ruoli associativi (cariche): assegnabili agli utenti staff dell'associazione,
 * da soli o insieme a "operatore"; i permessi si sommano.
 */
final class RuoliAssociazione
{
    public const AZIONI = [
        'view' => 'Vedere',
        'create' => 'Creare',
        'update' => 'Modificare',
        'delete' => 'Eliminare',
    ];

    public const MODULI = [
        'soci' => 'Soci e anagrafica',
        'iscrizioni' => 'Richieste di iscrizione',
        'tessere' => 'Tessere',
        'quote' => 'Quote associative',
        'economia' => 'Prima nota e donazioni',
        'eventi' => 'Eventi e prenotazioni',
        'presenze' => 'Presenze in sede (kiosk)',
        'volontari' => 'Volontari e turni',
        'abilitazioni' => 'Formazione e abilitazioni',
        'spazi' => 'Spazi e inventario',
        'progetti' => 'Progetti',
        'riunioni' => 'Riunioni e decisioni',
        'proposte' => 'Proposte dei soci',
        'segreteria' => 'Richieste alla segreteria',
        'verbali' => 'Verbali e protocollo',
        'documenti' => 'Documenti',
        'manuale' => 'Manuale operativo',
        'scadenze' => 'Scadenze',
        'email' => 'Email e SMTP',
        'comunicazione' => 'Annunci, newsletter e sondaggi',
        'relazioni' => 'Contatti esterni e sponsor',
        // Modalità ASD/SSD (issue #83): pagine visibili solo con la modalità attiva
        'corsi' => 'Corsi, abbonamenti e carnet',
        'istruttori' => 'Istruttori, docenti e compensi',
        'struttura' => 'Configurazione dell\'associazione',
        'api' => 'Chiavi API, webhook e azioni esterne',
    ];

    /**
     * Permessi puntuali fuori dalla griglia modulo × azione, con l'etichetta
     * mostrata nella pagina "Ruoli e permessi".
     */
    public const PERMESSI_SPECIALI = [
        // Conferma pagamento di una pre-iscrizione: crea quota pagata, ricevuta
        // e movimento di prima nota senza dare la modifica delle quote esistenti
        'iscrizioni.incasso' => 'Incasso allo sportello delle pre-iscrizioni',
        // Check-in agli eventi e appello delle assemblee (issue #74): scanner,
        // kiosk e presenze senza dare l'accesso ad anagrafica, quote e tessere
        'checkin.view' => 'Scanner, kiosk e presenze',
        'checkin.create' => 'Registrare check-in e presenze',
        // Dati sulla salute dei minori: all'inizio solo l'amministratore
        'minori.salute' => 'Schede riservate dei minori',
        // Dati sulla salute: all'inizio solo l'amministratore
        'sinistri.gestire' => 'Registro degli infortuni',
        // Persone aiutate, spesso fragili: all'inizio solo l'amministratore
        'beneficiari.gestire' => 'Schede dei beneficiari e numeri dei servizi',
        'beneficiari.consegnare' => 'Registrare i servizi con il solo codice del beneficiario',
        // Dato giudiziario: all'inizio solo l'amministratore
        'abilitazioni.riservate' => 'Controlli riservati (casellario)',
        // Il revisore non ce l'ha: elenca i soci e i promemoria dello staff
        'attivita.gestire' => 'Attività e promemoria interni',
        // Come verbali.view, ma non al revisore: è anche la posta delle persone
        'protocollo.view' => 'Vedere il protocollo',
        // Importi e soglie senza aprire la scheda della persona, con i suoi recapiti
        'compensi.view' => 'Compensi in sola lettura',
        // Apre il microfono: a parte l'amministratore, solo chi riceve il ruolo apposta
        'dettatura.usa' => 'Dettare a voce i testi lunghi, se la dettatura è attiva',
    ];

    /**
     * Ruoli che hanno ciascun permesso speciale (super admin e admin li hanno tutti).
     *
     * @var array<string, list<string>>
     */
    private const RUOLI_PERMESSI_SPECIALI = [
        'iscrizioni.incasso' => ['operatore', 'presidente', 'vicepresidente', 'segretario', 'tesoriere', 'responsabile_sede'],
        // Non a operatore e responsabile di sede: il check-in degli eventi lo
        // fanno già con eventi.update / tessere.view, e checkin.* apre anche
        // l'appello delle assemblee, che è governance (modulo riunioni)
        'checkin.view' => ['presidente', 'vicepresidente', 'segretario', 'addetto_checkin'],
        'checkin.create' => ['presidente', 'vicepresidente', 'segretario', 'addetto_checkin'],
        'minori.salute' => ['referente_minori'],
        'sinistri.gestire' => ['referente_infortuni'],
        'beneficiari.gestire' => ['referente_beneficiari'],
        'beneficiari.consegnare' => ['referente_beneficiari', 'addetto_servizi'],
        'abilitazioni.riservate' => ['referente_controlli'],
        'attivita.gestire' => [
            'operatore', 'presidente', 'vicepresidente', 'segretario', 'tesoriere', 'consigliere', 'responsabile_sede', 'volontario',
            'addetto_checkin', 'referente_minori', 'referente_infortuni', 'referente_beneficiari', 'addetto_servizi', 'referente_controlli',
        ],
        'protocollo.view' => ['operatore', 'presidente', 'vicepresidente', 'segretario', 'tesoriere', 'consigliere'],
        'compensi.view' => ['revisore'],
        'dettatura.usa' => ['dettatura'],
    ];

    /** Ruoli assegnabili agli utenti staff dalla pagina "Ruoli e permessi" */
    public const RUOLI_STAFF = [
        'operatore' => ['label' => 'Operatore', 'descrizione' => 'Gestione operativa quotidiana: soci, tessere, quote, eventi, verbali e scadenze.'],
        'presidente' => ['label' => 'Presidente', 'descrizione' => 'Visione completa e gestione di tutte le attività, configurazione inclusa (senza chiavi API).'],
        'vicepresidente' => ['label' => 'Vicepresidente', 'descrizione' => 'Come il presidente, ma senza eliminare dati.'],
        'segretario' => ['label' => 'Segretario', 'descrizione' => 'Anagrafica, iscrizioni con incasso allo sportello, tessere, verbali, riunioni, documenti e comunicazioni.'],
        'tesoriere' => ['label' => 'Tesoriere', 'descrizione' => 'Quote, prima nota, donazioni, rendiconti dei progetti e compensi degli istruttori; soci in sola lettura, con l\'incasso della quota di chi si iscrive.'],
        'consigliere' => ['label' => 'Consigliere', 'descrizione' => 'Consultazione di tutte le attività dell\'associazione, senza modifiche.'],
        'revisore' => ['label' => 'Revisore o consulente', 'descrizione' => 'Solo lettura di prima nota, conti, fatture, rendiconti, giustificativi, compensi, soglie di legge e verbali, senza l\'anagrafica. Scegli qui sotto fino a quando vale. Se la persona ha anche altre cariche valgono i permessi di tutte.'],
        'responsabile_sede' => ['label' => 'Responsabile di sede', 'descrizione' => 'Soci, tessere, quote, eventi, volontari e spazi della propria sede; prima nota in inserimento. Va assegnato insieme alle sedi.'],
        'volontario' => ['label' => 'Volontario', 'descrizione' => 'Eventi, turni, spazi e documenti in sola lettura.'],
        'addetto_checkin' => ['label' => 'Addetto check-in', 'descrizione' => 'Solo scanner, kiosk e presenze di eventi e assemblee, e kiosk delle presenze in sede: nessun accesso ad anagrafica, quote, tessere ed export.'],
        'referente_minori' => ['label' => 'Referente dei minori', 'descrizione' => 'Apre le schede riservate dei minori e può registrare le tutele. Si aggiunge a un\'altra carica che vede i soci.'],
        'referente_infortuni' => ['label' => 'Referente degli infortuni', 'descrizione' => 'Tiene il registro degli infortuni, con i dati sulla salute. Serve vedere tutte le sedi; per collegare i soci si aggiunge a un\'altra carica che li vede.'],
        'referente_beneficiari' => ['label' => 'Referente dei beneficiari', 'descrizione' => 'Gestisce le schede dei beneficiari e i numeri dei servizi. Serve vedere tutte le sedi.'],
        'addetto_servizi' => ['label' => 'Addetto ai servizi', 'descrizione' => 'Registra i servizi con il solo codice o la tessera del beneficiario, senza vedere le schede. Serve vedere tutte le sedi.'],
        'referente_controlli' => ['label' => 'Referente dei controlli', 'descrizione' => 'Registra e vede i controlli riservati, come il casellario. Si aggiunge a un\'altra carica che gestisce le abilitazioni.'],
        'dettatura' => ['label' => 'Dettatura vocale', 'descrizione' => 'Detta a voce verbali, comunicazioni, annunci e lettere che può già scrivere, se la dettatura è attiva in Configurazioni. Si aggiunge a un\'altra carica.'],
    ];

    /**
     * Permessi per modulo di ciascun ruolo: lettere v/c/u/d = view/create/update/delete.
     *
     * @return array<string, array<string, string>>
     */
    private static function matrice(): array
    {
        $tutto = array_fill_keys(array_keys(self::MODULI), 'vcud');
        $presidente = array_fill_keys(array_keys(self::MODULI), 'vcud');
        $presidente['soci'] = $presidente['tessere'] = $presidente['quote'] = $presidente['economia'] = 'vcu';
        $presidente['email'] = 'vcu';
        $presidente['struttura'] = 'vu';
        unset($presidente['api']);

        return [
            'super_admin' => $tutto,
            'admin_associazione' => $tutto,
            // Invariato rispetto alla versione precedente; i nuovi moduli ereditano
            // i permessi della famiglia che li autorizzava prima (economia da quote,
            // iscrizioni/volontari da soci, spazi da eventi, comunicazione da email).
            'operatore' => [
                'soci' => 'vcud', 'tessere' => 'vcud', 'quote' => 'vcud', 'eventi' => 'vcud',
                'verbali' => 'vcud', 'scadenze' => 'vcud', 'documenti' => 'vc', 'email' => 'v',
                'economia' => 'vcud', 'iscrizioni' => 'vcud', 'volontari' => 'vcud', 'spazi' => 'vcud',
                'comunicazione' => 'v', 'manuale' => 'v', 'presenze' => 'vcd', 'corsi' => 'vcud', 'abilitazioni' => 'vcud',
                'segreteria' => 'vu',
            ],
            'presidente' => $presidente,
            'vicepresidente' => array_map(fn (string $a) => str_replace('d', '', $a), $presidente),
            'segretario' => [
                'soci' => 'vcud', 'iscrizioni' => 'vcud', 'tessere' => 'vcud', 'quote' => 'v',
                'eventi' => 'vcu', 'volontari' => 'v', 'spazi' => 'v', 'progetti' => 'v',
                'riunioni' => 'vcud', 'proposte' => 'vcud', 'segreteria' => 'vcud', 'verbali' => 'vcud', 'documenti' => 'vcud', 'manuale' => 'vcud', 'scadenze' => 'vcud',
                'email' => 'vcu', 'comunicazione' => 'vcud', 'relazioni' => 'vcu', 'struttura' => 'v',
                'presenze' => 'vcd', 'corsi' => 'vcud', 'istruttori' => 'v', 'abilitazioni' => 'vcud',
            ],
            'tesoriere' => [
                'soci' => 'v', 'iscrizioni' => 'v', 'tessere' => 'vu', 'quote' => 'vcud', 'economia' => 'vcud',
                'eventi' => 'v', 'progetti' => 'vu', 'riunioni' => 'v', 'verbali' => 'v', 'abilitazioni' => 'v',
                'documenti' => 'vc', 'manuale' => 'v', 'scadenze' => 'vcu', 'relazioni' => 'vcu', 'corsi' => 'v',
                // Compensi degli istruttori: dati economici, non a operatore e responsabile di sede
                'istruttori' => 'vcud',
            ],
            'consigliere' => array_fill_keys(
                ['soci', 'iscrizioni', 'tessere', 'quote', 'economia', 'eventi', 'presenze', 'volontari', 'spazi', 'progetti', 'riunioni', 'proposte', 'verbali', 'documenti', 'manuale', 'scadenze', 'comunicazione', 'relazioni', 'corsi'],
                'v',
            ),
            // Persona esterna: conti e verbali, mai l'anagrafica. I compensi con il permesso speciale
            'revisore' => ['economia' => 'v', 'verbali' => 'v'],
            'responsabile_sede' => [
                'soci' => 'vcu', 'iscrizioni' => 'v', 'tessere' => 'vcu', 'quote' => 'vcu', 'economia' => 'vc',
                'eventi' => 'vcud', 'volontari' => 'vcud', 'spazi' => 'vcu', 'documenti' => 'vc',
                'manuale' => 'v', 'scadenze' => 'v', 'comunicazione' => 'v', 'presenze' => 'vcd',
                'corsi' => 'vcud', 'abilitazioni' => 'vcu', 'segreteria' => 'vu',
            ],
            // Il volontario all'ingresso usa il kiosk, senza riepilogo né cancellazioni
            'volontario' => ['eventi' => 'v', 'volontari' => 'v', 'spazi' => 'v', 'documenti' => 'v', 'manuale' => 'v', 'presenze' => 'c'],
            // I permessi speciali checkin.* (RUOLI_PERMESSI_SPECIALI) e, come il
            // volontario all'ingresso, il kiosk delle presenze in sede (#49):
            // registra gli ingressi, senza riepilogo né cancellazioni. La ricerca
            // del kiosk, senza soci.view, propone solo soci attivi e non cerca
            // per email o telefono
            'addetto_checkin' => ['manuale' => 'v', 'presenze' => 'c'],
            // Solo il permesso speciale: si somma a una carica che vede i soci
            'referente_minori' => ['manuale' => 'v'],
            'referente_controlli' => ['manuale' => 'v', 'abilitazioni' => 'v'],
            'referente_beneficiari' => ['manuale' => 'v'],
            'addetto_servizi' => ['manuale' => 'v'],
            'referente_infortuni' => ['manuale' => 'v'],
            'dettatura' => ['manuale' => 'v'],
        ];
    }

    /**
     * Tutti i permessi dell'applicazione.
     *
     * @return list<string>
     */
    public static function tuttiIPermessi(): array
    {
        $permessi = [];
        foreach (array_keys(self::MODULI) as $modulo) {
            foreach (array_keys(self::AZIONI) as $azione) {
                $permessi[] = "{$modulo}.{$azione}";
            }
        }

        return [...$permessi, ...array_keys(self::PERMESSI_SPECIALI)];
    }

    /**
     * @return list<string>
     */
    public static function ruoli(): array
    {
        return array_keys(self::matrice());
    }

    /**
     * Permessi di un ruolo, es. ['soci.view', 'soci.create', …].
     *
     * @return list<string>
     */
    public static function permessi(string $ruolo): array
    {
        $lettere = ['v' => 'view', 'c' => 'create', 'u' => 'update', 'd' => 'delete'];
        $permessi = [];
        foreach (self::matrice()[$ruolo] ?? [] as $modulo => $azioni) {
            foreach (str_split($azioni) as $lettera) {
                $permessi[] = "{$modulo}.{$lettere[$lettera]}";
            }
        }

        foreach (self::RUOLI_PERMESSI_SPECIALI as $permesso => $ruoli) {
            if (in_array($ruolo, ['super_admin', 'admin_associazione', ...$ruoli], true)) {
                $permessi[] = $permesso;
            }
        }

        return $permessi;
    }

    public static function label(string $ruolo): string
    {
        return self::RUOLI_STAFF[$ruolo]['label'] ?? match ($ruolo) {
            'super_admin' => 'Super admin',
            'admin_associazione' => 'Amministratore',
            default => ucfirst($ruolo),
        };
    }
}
