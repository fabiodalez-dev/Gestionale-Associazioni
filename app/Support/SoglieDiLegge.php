<?php

namespace App\Support;

/**
 * Soglie di legge seguite dal gestionale, con la norma da cui vengono.
 * Lette su Normattiva il 24 dicembre 2026: quando una norma cambia si
 * aggiornano qui e si cambia VERIFICATE_IL.
 */
final class SoglieDiLegge
{
    /** @api mostrata nella vista */
    public const VERIFICATE_IL = '2026-12-24';

    /** @api norme fiscali, rilette in un altro giorno */
    public const FISCALI_VERIFICATE_IL = '2026-12-25';

    /** Rendiconto per cassa: enti senza personalità giuridica (art. 13, c. 2). */
    public const RENDICONTO_CASSA = 300000;

    /** Rendiconto per cassa in forma aggregata, per tutti (art. 13, c. 2-bis). */
    public const RENDICONTO_AGGREGATO = 60000;

    public const COMPENSI_PUBBLICATI = 100000;

    public const BILANCIO_SOCIALE = 1000000;

    /** Due limiti su tre per due esercizi di seguito. */
    public const ORGANO_CONTROLLO = ['attivo' => 150000, 'entrate' => 300000, 'dipendenti' => 7];

    public const REVISIONE_LEGALE = ['attivo' => 1500000, 'entrate' => 3000000, 'dipendenti' => 20];

    /** Attività diverse: basta rispettare una delle due percentuali. */
    public const DIVERSE_SU_ENTRATE = 30;

    public const DIVERSE_SU_COSTI = 66;

    public const LAVORATORI_SU_VOLONTARI = 50;

    public const LAVORATORI_SU_SOCI = 20;

    public const SOCI_MINIMI = 7;

    /** Contanti: vietati da questi importi compresi. */
    public const CONTANTI = 5000;

    public const CONTANTI_SPORT = 1000;

    /**
     * Regole fiscali del Codice del Terzo settore: valgono dal periodo
     * d'imposta che comincia dopo questo giorno (art. 104, c. 2).
     */
    public const FISCO_TERZO_SETTORE_DOPO = '2025-12-31';

    /** Forfettario di ODV e APS: ricavi del periodo precedente (art. 86, c. 1). */
    public const FORFETTARIO = 85000;

    /** Legge 398/1991: proventi commerciali del periodo. L'importo vale dal 2017. */
    public const REGIME_398 = 400000;

    /** @var array<string, array{0: string, 1: string}> codice => [norma, indirizzo su Normattiva] */
    private const NORME = [
        'rendiconto' => ['art. 13 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art13'],
        'compensi' => ['art. 14, comma 2, Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art14'],
        'bilancio_sociale' => ['art. 14, comma 1, Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art14'],
        'organo_controllo' => ['art. 30 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art30'],
        'revisione' => ['art. 31 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art31'],
        'lavoratori_odv' => ['art. 33 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art33'],
        'lavoratori_aps' => ['art. 36 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art36'],
        'soci_odv' => ['art. 32 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art32'],
        'soci_aps' => ['art. 35 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art35'],
        'contanti' => ['art. 49 D.Lgs. 231/2007', 'decreto.legislativo:2007-11-21;231~art49'],
        'ente_commerciale' => ['art. 79, commi 5 e 5-bis, Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art79'],
        'forfettario' => ['art. 86 Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art86'],
        'legge_398' => ['art. 1 legge 398/1991', 'legge:1991-12-16;398~art1'],
        'legge_398_runts' => ['art. 89, comma 1, lettera c), Codice del Terzo settore', 'decreto.legislativo:2017-07-03;117~art89'],
        'contanti_sport' => ['art. 25, comma 5, legge 133/1999', 'legge:1999-05-13;133~art25'],
    ];

    /** @return array{norma: string, url: string} */
    public static function norma(string $codice): array
    {
        if ($codice === 'diverse') {
            return ['norma' => 'artt. 3 e 4 DM 107/2021', 'url' => 'https://www.normattiva.it/uri-res/N2Ls?urn:nir:ministero.lavoro.e.politiche.sociali:decreto:2021-05-19;107~art3'];
        }

        return ['norma' => self::NORME[$codice][0], 'url' => 'https://www.normattiva.it/uri-res/N2Ls?urn:nir:stato:'.self::NORME[$codice][1]];
    }
}
