<?php

namespace App\Support;

use App\Models\CategoriaMovimento;
use App\Services\Economia\PrimaNotaService;

/**
 * Voci del rendiconto per cassa degli enti del Terzo settore: Modello D
 * (DM 5 marzo 2020) e Modello E, in forma aggregata (DM 18 febbraio 2026).
 * Il Modello E ha le stesse sezioni del D senza il dettaglio delle voci.
 *
 * Il codice ("A.1") vale insieme al tipo: A.1 è "quote associative" tra le
 * entrate e "materie prime" tra le uscite.
 */
final class VociRendiconto
{
    /** Sezione degli investimenti e dei finanziamenti, fuori dalla gestione. */
    public const INVESTIMENTI = 'INV';

    /** Imposte dell'esercizio, dopo il totale della gestione. */
    public const IMPOSTE = 'IMP';

    /** Imposte sulle operazioni di investimento e disinvestimento. */
    public const IMPOSTE_INVESTIMENTI = 'IMP.INV';

    /** Giroconti tra cassa e banca: non sono né entrate né uscite. */
    public const ESCLUSA = 'NO';

    private const USCITE_GESTIONE = [
        1 => 'Materie prime, sussidiarie, di consumo e di merci',
        2 => 'Servizi',
        3 => 'Godimento di beni di terzi',
        4 => 'Personale',
        5 => 'Uscite diverse di gestione',
    ];

    /**
     * @var array<string, array{nome: string, uscita: array{titolo: string, voci: array<int, string>}, entrata: array{titolo: string, voci: array<int, string>}}>
     */
    public const SEZIONI = [
        'A' => [
            'nome' => 'attività di interesse generale',
            'uscita' => ['titolo' => 'Uscite da attività di interesse generale', 'voci' => self::USCITE_GESTIONE],
            'entrata' => ['titolo' => 'Entrate da attività di interesse generale', 'voci' => [
                1 => 'Entrate da quote associative e apporti dei fondatori',
                2 => 'Entrate dagli associati per attività mutuali',
                3 => 'Entrate per prestazioni e cessioni ad associati e fondatori',
                4 => 'Erogazioni liberali',
                5 => 'Entrate del 5 per mille',
                6 => 'Contributi da soggetti privati',
                7 => 'Entrate per prestazioni e cessioni a terzi',
                8 => 'Contributi da enti pubblici',
                9 => 'Entrate da contratti con enti pubblici',
                10 => 'Altre entrate',
            ]],
        ],
        'B' => [
            'nome' => 'attività diverse',
            'uscita' => ['titolo' => 'Uscite da attività diverse', 'voci' => self::USCITE_GESTIONE],
            'entrata' => ['titolo' => 'Entrate da attività diverse', 'voci' => [
                1 => 'Entrate per prestazioni e cessioni ad associati e fondatori',
                2 => 'Contributi da soggetti privati',
                3 => 'Entrate per prestazioni e cessioni a terzi',
                4 => 'Contributi da enti pubblici',
                5 => 'Entrate da contratti con enti pubblici',
                6 => 'Altre entrate',
            ]],
        ],
        'C' => [
            'nome' => 'attività di raccolta fondi',
            'uscita' => ['titolo' => 'Uscite da attività di raccolta fondi', 'voci' => [
                1 => 'Uscite per raccolte fondi abituali',
                2 => 'Uscite per raccolte fondi occasionali',
                3 => 'Altre uscite',
            ]],
            'entrata' => ['titolo' => 'Entrate da attività di raccolta fondi', 'voci' => [
                1 => 'Entrate da raccolte fondi abituali',
                2 => 'Entrate da raccolte fondi occasionali',
                3 => 'Altre entrate',
            ]],
        ],
        'D' => [
            'nome' => 'attività finanziarie e patrimoniali',
            'uscita' => ['titolo' => 'Uscite da attività finanziarie e patrimoniali', 'voci' => [
                1 => 'Su rapporti bancari',
                2 => 'Su investimenti finanziari',
                3 => 'Su patrimonio edilizio',
                4 => 'Su altri beni patrimoniali',
                5 => 'Altre uscite',
            ]],
            'entrata' => ['titolo' => 'Entrate da attività finanziarie e patrimoniali', 'voci' => [
                1 => 'Da rapporti bancari',
                2 => 'Da altri investimenti finanziari',
                3 => 'Da patrimonio edilizio',
                4 => 'Da altri beni patrimoniali',
                5 => 'Altre entrate',
            ]],
        ],
        'E' => [
            'nome' => 'supporto generale',
            'uscita' => ['titolo' => 'Uscite di supporto generale', 'voci' => [5 => 'Altre uscite'] + self::USCITE_GESTIONE],
            'entrata' => ['titolo' => 'Entrate di supporto generale', 'voci' => [
                1 => 'Entrate da distacco del personale',
                2 => 'Altre entrate di supporto generale',
            ]],
        ],
        self::INVESTIMENTI => [
            'nome' => 'investimenti e finanziamenti',
            'uscita' => ['titolo' => 'Uscite da investimenti in immobilizzazioni o da deflussi di capitale di terzi', 'voci' => [
                1 => 'Investimenti in immobilizzazioni inerenti alle attività di interesse generale',
                2 => 'Investimenti in immobilizzazioni inerenti alle attività diverse',
                3 => 'Investimenti in attività finanziarie e patrimoniali',
                4 => 'Rimborso di finanziamenti per quota capitale e di prestiti',
            ]],
            'entrata' => ['titolo' => 'Entrate da disinvestimenti in immobilizzazioni o da flussi di capitale di terzi', 'voci' => [
                1 => 'Disinvestimenti di immobilizzazioni inerenti alle attività di interesse generale',
                2 => 'Disinvestimenti di immobilizzazioni inerenti alle attività diverse',
                3 => 'Disinvestimenti di attività finanziarie e patrimoniali',
                4 => 'Ricevimento di finanziamenti e di prestiti',
            ]],
        ],
    ];

    /**
     * Voci di una sezione per tipo, in ordine di numero.
     *
     * @return array<int, string>
     */
    public static function voci(string $sezione, string $tipo): array
    {
        $voci = self::SEZIONI[$sezione][$tipo]['voci'];
        ksort($voci);

        return $voci;
    }

    /**
     * Opzioni per la select di una categoria, raggruppate per sezione.
     *
     * @return array<string, array<string, string>>
     */
    public static function opzioni(string $tipo): array
    {
        $gruppi = [];
        foreach (array_keys(self::SEZIONI) as $sezione) {
            $prefisso = $sezione === self::INVESTIMENTI ? '' : $sezione.') ';
            foreach (self::voci($sezione, $tipo) as $numero => $voce) {
                $gruppi[$prefisso.self::SEZIONI[$sezione][$tipo]['titolo']][$sezione.'.'.$numero] = $numero.') '.$voce;
            }
        }

        if ($tipo === CategoriaMovimento::TIPO_USCITA) {
            $gruppi['Imposte'] = [
                self::IMPOSTE => "Imposte dell'esercizio",
                self::IMPOSTE_INVESTIMENTI => 'Imposte su investimenti e disinvestimenti',
            ];
        }
        $gruppi['Fuori dal rendiconto'] = [self::ESCLUSA => 'Giroconti tra cassa e banca'];

        return $gruppi;
    }

    /**
     * @return list<string>
     */
    public static function codici(string $tipo): array
    {
        return array_map('strval', array_merge(...array_values(array_map('array_keys', self::opzioni($tipo)))));
    }

    /**
     * Voce proposta per le categorie automatiche dal significato certo. Le
     * altre dipendono dallo statuto e dal tipo di attività: si scelgono a mano.
     */
    public static function proposta(CategoriaMovimento $categoria): ?string
    {
        if ($categoria->tipo !== CategoriaMovimento::TIPO_ENTRATA) {
            return null;
        }

        return match ($categoria->nome) {
            PrimaNotaService::CATEGORIA_QUOTE => 'A.1',
            PrimaNotaService::CATEGORIA_DONAZIONI => 'A.4',
            default => null,
        };
    }
}
