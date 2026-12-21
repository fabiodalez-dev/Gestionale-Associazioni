<?php

namespace App\Settings;

/**
 * Modalità ASD/SSD (issue #83): funzioni per le associazioni e società
 * sportive dilettantistiche. Spenta di default: finché `attiva` è falso
 * rotte (middleware `asd`), menu "Sport" e controlli sul check-in restano
 * invisibili e l'associazione funziona come prima.
 *
 * Fase 1: certificati medici (promemoria multi-step e controllo al
 * check-in). Fase 2: mese di inizio della stagione sportiva. Fase 3: carnet
 * (ingressi esauriti, scalo al kiosk) e ambito del controllo del
 * certificato. Fase 4: soglie di riferimento per i compensi degli
 * istruttori. Fase 5: firma e certificato medico nei moduli pubblici. Fase
 * 6: soglie del widget dei carnet in esaurimento; le impostazioni fiscali
 * stanno in AsdFiscoSettings. Fase 8: familiari e codice fiscale del tutore
 * nell'iscrizione dal sito. Gruppi senza colonne su `associazioni`, quindi
 * senza migration delle impostazioni.
 */
class AsdSettings extends ImpostazioniAssociazione
{
    public const TIPO_ASD = 'asd';

    public const TIPO_SSD = 'ssd';

    /** @var array<string, string> */
    public const TIPI_ENTE = [
        self::TIPO_ASD => 'ASD - Associazione sportiva dilettantistica',
        self::TIPO_SSD => 'SSD - Società sportiva dilettantistica',
    ];

    /** Nessun controllo del certificato al check-in. */
    public const CHECKIN_NESSUNO = 'nessuno';

    /** Check-in registrato, con un avviso per chi può vedere il socio. */
    public const CHECKIN_AVVISO = 'avviso';

    /** Check-in rifiutato con certificato scaduto o mancante. */
    public const CHECKIN_BLOCCO = 'blocco';

    /** @var array<string, string> */
    public const MODALITA_CHECKIN = [
        self::CHECKIN_NESSUNO => 'Nessun controllo',
        self::CHECKIN_AVVISO => 'Registra il check-in e mostra un avviso',
        self::CHECKIN_BLOCCO => 'Rifiuta il check-in',
    ];

    /** Il certificato si controlla a ogni check-in. */
    public const AMBITO_OVUNQUE = 'ovunque';

    /** Il certificato si controlla solo al check-in delle lezioni dei corsi. */
    public const AMBITO_SOLO_LEZIONI = 'solo_lezioni';

    /** @var array<string, string> */
    public const AMBITI_CERTIFICATO = [
        self::AMBITO_OVUNQUE => 'A ogni check-in (eventi, lezioni, presenze in sede)',
        self::AMBITO_SOLO_LEZIONI => 'Solo alle lezioni dei corsi',
    ];

    /** Lezione senza ingressi: check-in registrato con un avviso. */
    public const CARNET_AVVISO = 'avviso';

    /** Lezione senza ingressi: check-in rifiutato. */
    public const CARNET_BLOCCO = 'blocco';

    /** @var array<string, string> */
    public const MODALITA_CARNET = [
        self::CARNET_AVVISO => 'Registra il check-in e mostra un avviso',
        self::CARNET_BLOCCO => 'Rifiuta il check-in',
    ];

    /** Campo assente dai moduli pubblici (come senza modalità ASD). */
    public const MODULO_NO = 'no';

    /** Campo mostrato, si può lasciare vuoto. */
    public const MODULO_FACOLTATIVA = 'facoltativa';

    /** Campo mostrato e obbligatorio. */
    public const MODULO_OBBLIGATORIA = 'obbligatoria';

    /** @var array<string, string> */
    public const MODALITA_MODULO = [
        self::MODULO_NO => 'Non richiesta',
        self::MODULO_FACOLTATIVA => 'Facoltativa',
        self::MODULO_OBBLIGATORIA => 'Obbligatoria',
    ];

    /** Familiari che si possono aggiungere al massimo nell'iscrizione dal sito (fase 8). */
    public const FAMILIARI_MASSIMI = 6;

    /** @var list<int> */
    public const PROMEMORIA_PRIMA_DEFAULT = [30, 7];

    /** @var list<int> */
    public const PROMEMORIA_DOPO_DEFAULT = [1];

    public const ETA_ESENZIONE_DEFAULT = 6;

    /**
     * Età di esenzione massima: sotto i 6 anni l'attività non agonistica
     * non richiede il certificato, oltre non c'è esenzione da configurare.
     * Si può solo abbassare (o togliere con 0).
     */
    public const ETA_ESENZIONE_MASSIMA = 6;

    /** Mese di inizio della stagione sportiva (settembre). */
    public const MESE_INIZIO_STAGIONE_DEFAULT = 9;

    /**
     * Letta dalle viste delle configurazioni.
     *
     * @api
     *
     * @var array<int, string>
     */
    public const MESI = [
        1 => 'gennaio', 2 => 'febbraio', 3 => 'marzo', 4 => 'aprile', 5 => 'maggio', 6 => 'giugno',
        7 => 'luglio', 8 => 'agosto', 9 => 'settembre', 10 => 'ottobre', 11 => 'novembre', 12 => 'dicembre',
    ];

    /** Ingressi residui sotto cui un carnet compare tra quelli in esaurimento. */
    public const CARNET_SOGLIA_AVVISO_DEFAULT = 2;

    /** Soglie dei compensi configurabili al massimo. */
    public const MASSIMO_SOGLIE_COMPENSI = 5;

    /**
     * Soglie dei compensi proposte finché l'associazione non le cambia:
     * gli importi indicati dalla Riforma dello Sport al momento della
     * scrittura (contributi previdenziali e fiscale), da verificare con il
     * consulente perché la norma può cambiare.
     *
     * @var list<array{etichetta: string, importo: float}>
     */
    public const COMPENSI_SOGLIE_DEFAULT = [
        ['etichetta' => 'Soglia contributi previdenziali', 'importo' => 5000.0],
        ['etichetta' => 'Soglia fiscale', 'importo' => 15000.0],
    ];

    /** Percentuale di una soglia dei compensi da cui il riepilogo avvisa che ci si avvicina. */
    public const COMPENSI_PERCENTUALE_AVVISO_DEFAULT = 80;

    /** Un carnet che scade entro questi giorni è in esaurimento (widget della dashboard). */
    public const CARNET_GIORNI_SCADENZA_DEFAULT = 14;

    /** Giorni massimi della finestra di scadenza dei carnet in esaurimento. */
    public const CARNET_GIORNI_SCADENZA_MASSIMI = 365;

    /** Giorni massimi di uno step di promemoria (prima o dopo la scadenza). */
    public const GIORNI_MASSIMI_STEP = 365;

    /**
     * Giorni minimi di uno step: 0 prima della scadenza è il promemoria
     * del giorno stesso; dopo la scadenza si parte da 1 (lo 0 sarebbe lo
     * stesso giorno).
     */
    public const GIORNI_MINIMI_PRIMA = 0;

    public const GIORNI_MINIMI_DOPO = 1;

    public bool $attiva;

    /** 'asd' o 'ssd'. */
    public string $tipo_ente;

    /** @var list<int> Giorni prima della scadenza del certificato, decrescenti. */
    public array $certificati_promemoria_prima;

    /** @var list<int> Giorni dopo la scadenza del certificato, crescenti. */
    public array $certificati_promemoria_dopo;

    /** 'nessuno', 'avviso' o 'blocco'. */
    public string $certificato_blocco_checkin;

    /**
     * Sotto questa età (anni compiuti) il socio non ha bisogno del
     * certificato, salvo un certificato agonistico; 0 = nessuna esenzione,
     * al massimo ETA_ESENZIONE_MASSIMA.
     */
    public int $certificato_eta_esenzione;

    /**
     * Mese (1-12) in cui comincia la stagione sportiva. Conta solo con il
     * tesseramento a stagione (tipo scadenza "stagione"): vedi AnnoSociale.
     */
    public int $mese_inizio_stagione;

    /** 'ovunque' o 'solo_lezioni': dove vale il controllo del certificato al check-in. */
    public string $certificato_blocco_ambito;

    /**
     * 'avviso' o 'blocco': check-in a una lezione di chi non è iscritto
     * con un abbonamento a periodo e non ha ingressi su un carnet.
     */
    public string $carnet_senza_ingressi;

    /** Le presenze in sede (kiosk) scalano un ingresso dal carnet. */
    public bool $carnet_scala_al_kiosk;

    /**
     * Widget "Carnet in esaurimento" della dashboard (fase 6): carnet con
     * al massimo questi ingressi residui.
     */
    public int $carnet_soglia_avviso;

    /**
     * Widget "Carnet in esaurimento": carnet che scadono entro questi
     * giorni; 0 = la scadenza non conta, solo gli ingressi residui.
     */
    public int $carnet_giorni_scadenza;

    /**
     * Soglie annuali di riferimento per i compensi degli istruttori (per
     * anno solare, crescenti). Mai salvate valgono COMPENSI_SOGLIE_DEFAULT
     * (5.000 e 15.000 €); l'associazione le cambia o le toglie tutte (elenco
     * vuoto salvato = nessun avviso).
     *
     * Niente tag var: spatie/laravel-settings lo leggerebbe per i cast e
     * non conosce le array shape. Il tipo è solo per PHPStan.
     *
     * @phpstan-var list<array{etichetta: string, importo: float}>
     */
    public array $compensi_soglie;

    /** Da questa percentuale di una soglia (1-100) il riepilogo dei compensi avvisa che ci si avvicina. */
    public int $compensi_percentuale_avviso;

    /**
     * Firma tracciata nei moduli pubblici (pre-iscrizione e iscrizione dal
     * sito): 'no', 'facoltativa' o 'obbligatoria'. Firma elettronica
     * semplice (vedi FirmaModulo).
     */
    public string $firma_modulo;

    /** Certificato medico caricabile dai moduli pubblici: 'no', 'facoltativa' o 'obbligatoria'. */
    public string $certificato_modulo;

    /**
     * Familiari (figli, fratelli, genitori…) che chi si iscrive dal sito può
     * iscrivere con lo stesso modulo, fino a FAMILIARI_MASSIMI; 0 = nessuno,
     * il modulo resta per una persona sola (fase 8).
     */
    public int $familiari_modulo;

    /**
     * Codice fiscale del tutore nel modulo di iscrizione dal sito (fase 8),
     * per le ricevute intestate a chi paga: 'no', 'facoltativa' o
     * 'obbligatoria' (obbligatorio solo per chi è minorenne).
     */
    public string $cf_tutore_modulo;

    public static function group(): string
    {
        return 'asd';
    }

    /** Nessuna colonna corrispondente su `associazioni`. */
    public static function colonne(): array
    {
        return [];
    }

    /**
     * Finestra "in scadenza" del certificato: lo step di promemoria più
     * lontano dalla scadenza, così lo stato mostrato e il primo promemoria
     * coincidono.
     */
    public function giorniInScadenza(): int
    {
        return $this->certificati_promemoria_prima !== []
            ? max($this->certificati_promemoria_prima)
            : max(self::PROMEMORIA_PRIMA_DEFAULT);
    }

    /**
     * Il controllo del certificato vale per questo check-in? Sempre con
     * ambito "ovunque"; con "solo_lezioni" solo per le lezioni dei corsi.
     */
    public function certificatoPerCheckin(bool $lezione): bool
    {
        return $this->certificato_blocco_ambito === self::AMBITO_OVUNQUE || $lezione;
    }

    protected static function normalizza(array $valori): array
    {
        $tipo = $valori['tipo_ente'] ?? null;
        $checkin = $valori['certificato_blocco_checkin'] ?? null;
        $eta = $valori['certificato_eta_esenzione'] ?? null;
        $mese = $valori['mese_inizio_stagione'] ?? null;
        $ambito = $valori['certificato_blocco_ambito'] ?? null;
        $carnet = $valori['carnet_senza_ingressi'] ?? null;
        $firma = $valori['firma_modulo'] ?? null;
        $soglia = $valori['carnet_soglia_avviso'] ?? null;
        $giorniCarnet = $valori['carnet_giorni_scadenza'] ?? null;
        $percentuale = $valori['compensi_percentuale_avviso'] ?? null;
        $certificatoModulo = $valori['certificato_modulo'] ?? null;
        $familiari = $valori['familiari_modulo'] ?? null;
        $cfTutore = $valori['cf_tutore_modulo'] ?? null;

        $prima = self::giorni($valori['certificati_promemoria_prima'] ?? null, self::PROMEMORIA_PRIMA_DEFAULT, self::GIORNI_MINIMI_PRIMA);
        rsort($prima);
        $dopo = self::giorni($valori['certificati_promemoria_dopo'] ?? null, self::PROMEMORIA_DOPO_DEFAULT, self::GIORNI_MINIMI_DOPO);
        sort($dopo);

        return [
            'attiva' => filter_var($valori['attiva'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tipo_ente' => is_string($tipo) && array_key_exists($tipo, self::TIPI_ENTE) ? $tipo : self::TIPO_ASD,
            'certificati_promemoria_prima' => $prima,
            'certificati_promemoria_dopo' => $dopo,
            'certificato_blocco_checkin' => is_string($checkin) && array_key_exists($checkin, self::MODALITA_CHECKIN)
                ? $checkin
                : self::CHECKIN_NESSUNO,
            'certificato_eta_esenzione' => is_numeric($eta) ? max(0, min(self::ETA_ESENZIONE_MASSIMA, (int) $eta)) : self::ETA_ESENZIONE_DEFAULT,
            'mese_inizio_stagione' => is_numeric($mese) && (int) $mese >= 1 && (int) $mese <= 12
                ? (int) $mese
                : self::MESE_INIZIO_STAGIONE_DEFAULT,
            'certificato_blocco_ambito' => is_string($ambito) && array_key_exists($ambito, self::AMBITI_CERTIFICATO)
                ? $ambito
                : self::AMBITO_OVUNQUE,
            'carnet_senza_ingressi' => is_string($carnet) && array_key_exists($carnet, self::MODALITA_CARNET)
                ? $carnet
                : self::CARNET_AVVISO,
            'carnet_scala_al_kiosk' => filter_var($valori['carnet_scala_al_kiosk'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'carnet_soglia_avviso' => is_numeric($soglia) ? max(0, min(100, (int) $soglia)) : self::CARNET_SOGLIA_AVVISO_DEFAULT,
            'carnet_giorni_scadenza' => is_numeric($giorniCarnet)
                ? max(0, min(self::CARNET_GIORNI_SCADENZA_MASSIMI, (int) $giorniCarnet))
                : self::CARNET_GIORNI_SCADENZA_DEFAULT,
            'compensi_soglie' => self::soglie($valori['compensi_soglie'] ?? null),
            'compensi_percentuale_avviso' => is_numeric($percentuale) && (int) $percentuale >= 1 && (int) $percentuale <= 100
                ? (int) $percentuale
                : self::COMPENSI_PERCENTUALE_AVVISO_DEFAULT,
            'firma_modulo' => is_string($firma) && array_key_exists($firma, self::MODALITA_MODULO) ? $firma : self::MODULO_NO,
            'certificato_modulo' => is_string($certificatoModulo) && array_key_exists($certificatoModulo, self::MODALITA_MODULO)
                ? $certificatoModulo
                : self::MODULO_NO,
            'familiari_modulo' => is_numeric($familiari) ? max(0, min(self::FAMILIARI_MASSIMI, (int) $familiari)) : 0,
            'cf_tutore_modulo' => is_string($cfTutore) && array_key_exists($cfTutore, self::MODALITA_MODULO) ? $cfTutore : self::MODULO_NO,
        ];
    }

    /**
     * Soglie con etichetta e importo positivo, al massimo
     * MASSIMO_SOGLIE_COMPENSI, in ordine di importo. Le righe incomplete
     * del form si scartano. Mai salvate (null): COMPENSI_SOGLIE_DEFAULT.
     *
     * @return list<array{etichetta: string, importo: float}>
     */
    private static function soglie(mixed $valore): array
    {
        if ($valore === null) {
            return self::COMPENSI_SOGLIE_DEFAULT;
        }
        if (! is_array($valore)) {
            return [];
        }

        $soglie = [];
        foreach ($valore as $riga) {
            if (! is_array($riga)) {
                continue;
            }
            $etichetta = is_string($riga['etichetta'] ?? null) ? trim(mb_substr($riga['etichetta'], 0, 80)) : '';
            $importo = $riga['importo'] ?? null;
            if (is_string($importo)) {
                $importo = str_replace(',', '.', trim($importo));
            }
            if ($etichetta === '' || ! is_numeric($importo) || (float) $importo <= 0) {
                continue;
            }
            $soglie[] = ['etichetta' => $etichetta, 'importo' => round((float) $importo, 2)];
        }

        usort($soglie, fn (array $a, array $b) => $a['importo'] <=> $b['importo']);

        return array_slice($soglie, 0, self::MASSIMO_SOGLIE_COMPENSI);
    }

    /**
     * Elenco di giorni senza duplicati, tra $minimo e GIORNI_MASSIMI_STEP. Un
     * valore mai salvato (null) vale il default; un elenco vuoto salvato
     * resta vuoto (nessun promemoria). Accetta anche "30, 7" dal form.
     *
     * @param  list<int>  $default
     * @return list<int>
     */
    private static function giorni(mixed $valore, array $default, int $minimo): array
    {
        if ($valore === null) {
            return $default;
        }

        if (is_string($valore)) {
            $valore = $valore === '' ? [] : (preg_split('/[\s,;]+/', trim($valore), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        }

        if (! is_array($valore)) {
            return $default;
        }

        $giorni = [];
        foreach ($valore as $giorno) {
            if (is_numeric($giorno) && (int) $giorno >= $minimo && (int) $giorno <= self::GIORNI_MASSIMI_STEP) {
                $giorni[] = (int) $giorno;
            }
        }

        return array_values(array_unique($giorni));
    }
}
