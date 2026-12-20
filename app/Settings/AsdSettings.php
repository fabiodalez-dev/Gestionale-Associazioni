<?php

namespace App\Settings;

/**
 * Modalità ASD/SSD (issue #83): funzioni per le associazioni e società
 * sportive dilettantistiche. Spenta di default: finché `attiva` è falso
 * rotte (middleware `asd`), menu "Sport" e controlli sul check-in restano
 * invisibili e l'associazione funziona come prima.
 *
 * Fase 1: certificati medici (promemoria multi-step e controllo al
 * check-in). Fase 2: mese di inizio della stagione sportiva. Le fasi successive (stagione sportiva, corsi, istruttori,
 * fisco) aggiungono qui le loro proprietà: un gruppo nuovo senza colonne
 * su `associazioni`, quindi senza migration delle impostazioni.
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

    /** @var list<int> */
    public const PROMEMORIA_PRIMA_DEFAULT = [30, 7];

    /** @var list<int> */
    public const PROMEMORIA_DOPO_DEFAULT = [1];

    public const ETA_ESENZIONE_DEFAULT = 6;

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

    /** Giorni massimi di uno step di promemoria (prima o dopo la scadenza). */
    public const GIORNI_MASSIMI_STEP = 365;

    public bool $attiva;

    /** 'asd' o 'ssd'. */
    public string $tipo_ente;

    /** @var list<int> Giorni prima della scadenza del certificato, decrescenti. */
    public array $certificati_promemoria_prima;

    /** @var list<int> Giorni dopo la scadenza del certificato, crescenti. */
    public array $certificati_promemoria_dopo;

    /** 'nessuno', 'avviso' o 'blocco'. */
    public string $certificato_blocco_checkin;

    /** Sotto questa età (anni compiuti) il socio non ha bisogno del certificato; 0 = nessuna esenzione. */
    public int $certificato_eta_esenzione;

    /**
     * Mese (1-12) in cui comincia la stagione sportiva. Conta solo con il
     * tesseramento a stagione (tipo scadenza "stagione"): vedi AnnoSociale.
     */
    public int $mese_inizio_stagione;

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

    protected static function normalizza(array $valori): array
    {
        $tipo = $valori['tipo_ente'] ?? null;
        $checkin = $valori['certificato_blocco_checkin'] ?? null;
        $eta = $valori['certificato_eta_esenzione'] ?? null;
        $mese = $valori['mese_inizio_stagione'] ?? null;

        $prima = self::giorni($valori['certificati_promemoria_prima'] ?? null, self::PROMEMORIA_PRIMA_DEFAULT);
        rsort($prima);
        $dopo = self::giorni($valori['certificati_promemoria_dopo'] ?? null, self::PROMEMORIA_DOPO_DEFAULT);
        sort($dopo);

        return [
            'attiva' => filter_var($valori['attiva'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tipo_ente' => is_string($tipo) && array_key_exists($tipo, self::TIPI_ENTE) ? $tipo : self::TIPO_ASD,
            'certificati_promemoria_prima' => $prima,
            'certificati_promemoria_dopo' => $dopo,
            'certificato_blocco_checkin' => is_string($checkin) && array_key_exists($checkin, self::MODALITA_CHECKIN)
                ? $checkin
                : self::CHECKIN_NESSUNO,
            'certificato_eta_esenzione' => is_numeric($eta) ? max(0, min(18, (int) $eta)) : self::ETA_ESENZIONE_DEFAULT,
            'mese_inizio_stagione' => is_numeric($mese) && (int) $mese >= 1 && (int) $mese <= 12
                ? (int) $mese
                : self::MESE_INIZIO_STAGIONE_DEFAULT,
        ];
    }

    /**
     * Elenco di giorni senza duplicati, tra 1 e GIORNI_MASSIMI_STEP. Un
     * valore mai salvato (null) vale il default; un elenco vuoto salvato
     * resta vuoto (nessun promemoria). Accetta anche "30, 7" dal form.
     *
     * @param  list<int>  $default
     * @return list<int>
     */
    private static function giorni(mixed $valore, array $default): array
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
            if (is_numeric($giorno) && (int) $giorno >= 1 && (int) $giorno <= self::GIORNI_MASSIMI_STEP) {
                $giorni[] = (int) $giorno;
            }
        }

        return array_values(array_unique($giorni));
    }
}
